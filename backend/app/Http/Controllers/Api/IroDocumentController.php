<?php
// [FEATURE: IRO Admin Workflow] - supports document intake, file handling, and administrative workflow processing.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentDepartmentReview;
use App\Models\DocumentFile;
use App\Models\Profile;
use App\Services\DocumentFileService;
use App\Services\TrackingNumberService;
use App\Support\DocumentPayload;
use App\Support\Pagination;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class IroDocumentController extends Controller
{
    // Receives the shared file service used by history and engagement edits.
    public function __construct(
        private readonly DocumentFileService $documentFiles
    ) {
    }

    private ?Collection $activeLegalCounsel = null;

    private ?Collection $departments = null;

    // Lists documents currently waiting for direct IRO Admin action.
    public function incoming(Request $request): JsonResponse
    {
        $profile = $this->ensureIro($request);

        return $this->documents(
            'Incoming documents loaded successfully.',
            $request,
            'submitted_at',
            [
                Document::STATUS_LOGGED,
                Document::STATUS_CORRECTION_REQUIRED,
            ],
            $profile,
            $profile->role === Profile::ROLE_IRO_ADMIN,
            true,
            true,
            true
        );
    }

    // Returns one visible document with assignment and routing choices.
    public function show(Request $request, string $id): JsonResponse
    {
        $profile = $this->ensureIro($request);

        $document = Document::query()
            ->with(['department', 'submitter'])
            ->whereKey($id)
            ->whereNotIn('status', $this->hiddenIroStatuses())
            ->firstOrFail();

        $payload = [
            ...$this->iroPayload($document),
            'created_by' => $this->creatorPayload($document),
            'current_assignment' => $this->currentAssignment($document),
            'reassignment_destinations' =>
                $this->reassignmentDestinations($document),
        ];

        return $this->success(
            'Document loaded successfully.',
            $payload,
            ['document' => $payload]
        );
    }

    // Records the first time this IRO Admin opens the document.
    public function markViewed(Request $request, string $id): JsonResponse
    {
        $profile = $this->ensureIro($request);
        $document = Document::query()
            ->whereKey($id)
            ->whereNotIn('status', $this->hiddenIroStatuses())
            ->firstOrFail();

        $view = AuditLog::query()->firstOrCreate(
            [
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'action' => 'document.viewed',
            ],
            ['metadata' => []]
        );

        return $this->success(
            'Document view recorded successfully.',
            [
                'viewed' => true,
                'viewed_at' => $view->created_at?->toISOString(),
            ]
        );
    }

    // Returns the original and approved document versions for comparison.
    public function history(Request $request, string $id): JsonResponse
    {
        $this->ensureIroAdmin($request);

        $document = Document::query()
            ->whereKey($id)
            ->whereNotIn('status', $this->hiddenIroStatuses())
            ->firstOrFail();
        $filesByVersion = DocumentFile::query()
            ->where('document_id', $document->id)
            ->whereNull('deleted_at')
            ->orderBy('version')
            ->get()
            ->keyBy('version');

        $originalFile = $filesByVersion->get(1);
        $approvedReview = DocumentDepartmentReview::query()
            ->where('document_id', $document->id)
            ->whereNotNull('approved_at')
            ->orderByDesc('approved_at')
            ->first();
        $approvedFile = $approvedReview
            ? $filesByVersion->get($approvedReview->version)
            : null;

        return response()->json([
            'success' => true,
            'message' => 'IRO document history versions loaded successfully.',
            'original' => $originalFile ? [
                'file' => $this->documentFiles->payload($originalFile),
            ] : null,
            'approved_document' => $approvedFile ? [
                'file' => $this->documentFiles->payload($approvedFile),
                'approved_at' => $approvedReview->approved_at?->toISOString(),
                'approved_version' => $approvedReview->version,
            ] : null,
        ]);
    }

    // Lists documents across the statuses shown in the IRO tracker.
    public function status(Request $request): JsonResponse
    {
        $profile = $this->ensureIro($request);

        return $this->documents(
            'Status documents loaded successfully.',
            $request,
            'updated_at',
            [
                Document::STATUS_SUBMITTED,
                Document::STATUS_DEPARTMENT_REVIEW,
                Document::STATUS_PARTNER_REVIEW_COMPLETE,
                Document::STATUS_LOGGED,
                Document::STATUS_UNDER_LEGAL_REVIEW,
                Document::STATUS_CORRECTION_REQUIRED,
                Document::STATUS_CORRECTIONS_NEEDED,
                Document::STATUS_APPROVED,
                Document::STATUS_ARCHIVED,
            ],
            $profile
        );
    }

    // Lists active documents that have another valid destination.
    public function reassignable(Request $request): JsonResponse
    {
        $profile = $this->ensureIroAdmin($request);
        $options = Pagination::options(
            $request,
            ['updated_at', 'tracking_number', 'status'],
            'updated_at',
            Document::workflowStatuses()
        );

        $query = Document::query()
            ->with([
                'department',
                'legalCounsel',
                'latestReassignment',
                'submitter',
            ])
            ->whereNotIn('status', [
                Document::STATUS_ARCHIVED,
                ...$this->hiddenIroStatuses(),
            ])
            ->orderBy($options['sort'], $options['direction']);

        $items = $query->get()
            ->map(fn (Document $document): array =>
                $this->payloadFor($profile, $document)
            )
            ->filter(fn (array $document): bool =>
                count($document['reassignment_destinations']) > 0
            )
            ->values();

        $documents = new LengthAwarePaginator(
            $items->forPage($options['page'], $options['per_page'])->values(),
            $items->count(),
            $options['per_page'],
            $options['page'],
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return $this->success(
            'Reassignable documents loaded successfully.',
            $documents->items(),
            [
                'documents' => $documents->items(),
                'meta' => Pagination::meta($documents),
            ]
        );
    }

    // Creates an engagement owned directly by the IRO Admin office.
    public function store(Request $request): JsonResponse
    {
        $profile = $this->ensureIro($request);
        $departmentAssigned = $request->filled('department_id');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'document_type' => [
                'required',
                'string',
                'in:MOA,MOU',
            ],
            'department_id' => ['nullable', 'uuid', 'exists:departments,id'],
            'partner_institution' => [
                $departmentAssigned ? 'nullable' : 'required',
                'string',
                'max:255',
            ],
            'partner_email' => [
                $departmentAssigned ? 'nullable' : 'required',
                'email',
                'max:255',
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'partnership_type' => ['required', 'string', 'max:255'],
            'partnership_scope' => [
                'required',
                Rule::in(['Local', 'International']),
            ],
            'contact_person' => ['required', 'string', 'max:255'],
            'contact_position' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['required', 'email', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:100'],
            'urgency' => ['required', 'string', 'max:255'],
            'requested_completion_date' => ['nullable', 'date'],
        ]);

        if ($departmentAssigned) {
            $department = Department::query()->findOrFail($validated['department_id']);
            $validated['partner_institution'] = $department->name;
            $validated['partner_email'] = $department->email;
        }

        $document = $this->createDocumentWithTrackingNumber(
            $validated,
            $profile,
            Document::STATUS_LOGGED
        );

        AuditLog::query()->create([
            'actor_id' => $document->submitted_by,
            'document_id' => $document->id,
            'action' => 'iro_admin.document.created',
            'metadata' => [
                'tracking_number' => $document->tracking_number,
                'document_type' => $document->document_type,
                'partner_institution' => $document->partner_institution,
                'urgency' => $document->urgency,
            ],
        ]);

        return $this->documentResponse(
            'Document created successfully.',
            $document
        );
    }

    // Updates editable engagement fields and optionally creates a file version.
    public function updateEngagement(Request $request, string $id): JsonResponse
    {
        $profile = $this->ensureIroAdmin($request);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'document_type' => ['required', Rule::in(['MOA', 'MOU'])],
            'partnership_type' => ['required', 'string', 'max:255'],
            'partnership_scope' => [
                'required',
                Rule::in(['Local', 'International']),
            ],
            'department_id' => ['required', 'uuid', 'exists:departments,id'],
            'partner_institution' => ['required', 'string', 'max:255'],
            'partner_email' => ['required', 'email', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'contact_person' => ['required', 'string', 'max:255'],
            'contact_position' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['required', 'email', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:100'],
            'agreement_file' => [
                'nullable',
                'file',
                'min:1',
                'max:25600',
                'mimetypes:application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.oasis.opendocument.text',
            ],
        ]);
        $editable = [
            'title',
            'document_type',
            'partnership_type',
            'partnership_scope',
            'department_id',
            'partner_institution',
            'partner_email',
            'description',
            'contact_person',
            'contact_position',
            'contact_email',
            'contact_number',
        ];

        $result = DB::transaction(function () use (
            $id,
            $profile,
            $validated,
            $editable,
            $request
        ): array {
            $document = $this->lockedDocument($id);
            $this->requireEditableAdminEngagement($document);
            $before = collect($editable)
                ->mapWithKeys(fn (string $field): array => [
                    $field => $document->getAttribute($field),
                ])
                ->all();
            $updates = collect($validated)->only($editable)->all();
            $document->update($updates);

            $file = $request->hasFile('agreement_file')
                ? $this->documentFiles->upload(
                    $document,
                    $profile,
                    $request->file('agreement_file')
                )
                : null;
            $changes = collect($updates)
                ->filter(fn (mixed $value, string $field): bool =>
                    $before[$field] !== $value
                )
                ->mapWithKeys(fn (mixed $value, string $field): array => [
                    $field => [
                        'from' => $before[$field],
                        'to' => $value,
                    ],
                ])
                ->all();

            AuditLog::query()->create([
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'document_file_id' => $file['id'] ?? null,
                'action' => 'iro_admin.engagement.updated',
                'metadata' => [
                    'changes' => $changes,
                    'document_version' => $file['version'] ?? null,
                    'file_revised' => $file !== null,
                ],
            ]);

            return [
                'document' => $document->refresh(),
                'file' => $file,
            ];
        });

        $payload = [
            ...$this->iroPayload($result['document']),
            'can_edit_engagement' => $this->canEditAdminEngagement(
                $result['document']
            ),
        ];

        return $this->success(
            'Engagement updated successfully.',
            $payload,
            [
                'document' => $payload,
                'file' => $result['file'],
            ]
        );
    }

    // Creates a document and retries when a tracking number collision occurs.
    private function createDocumentWithTrackingNumber(
        array $validated,
        Profile $profile,
        string $status
    ): Document {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use (
                    $validated,
                    $profile,
                    $status
                ) {
                    $createdAt = now();

                    return Document::query()->create([
                        ...$validated,
                        'tracking_number' => app(TrackingNumberService::class)
                            ->generateForDate($createdAt),
                        'renewal_status' => $validated['expiry_date'] ?? null
                            ? Document::RENEWAL_ACTIVE
                            : Document::RENEWAL_NOT_REQUIRED,
                        'submitted_by' => $profile->id,
                        'status' => $status,
                        'submitted_at' => $createdAt,
                    ]);
                });
            } catch (QueryException $exception) {
                if ($attempt === 3 ||
                    !$this->isDuplicateTrackingNumberError($exception->getMessage())
                ) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Unable to generate a unique tracking number.');
    }

    // Detects database errors caused by duplicate tracking numbers.
    private function isDuplicateTrackingNumberError(string $message): bool
    {
        return str_contains($message, 'documents_tracking_number_unique') ||
            str_contains($message, 'documents_tracking_number_unique_idx') ||
            str_contains($message, 'tracking_number');
    }

    // Moves a submitted document into the IRO review queue.
    public function markLogged(
        Request $request,
        string $id
    ): JsonResponse {
        $profile = $this->ensureIro($request);

        $document = DB::transaction(function () use ($id, $profile) {
            $document = $this->lockedDocument($id);

            if ($document->status !== Document::STATUS_SUBMITTED) {
                throw ValidationException::withMessages([
                    'status' => 'Only submitted documents can be logged.',
                ]);
            }

            $document->update([
                'status' => Document::STATUS_LOGGED,
            ]);
            AuditLog::query()->create([
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'action' => 'iro_admin.document.logged',
                'metadata' => ['previous_status' => Document::STATUS_SUBMITTED, 'new_status' => Document::STATUS_LOGGED],
            ]);

            return $document->refresh();
        });

        return $this->documentResponse(
            'Document marked as logged.',
            $document
        );
    }

    // Assigns a logged document to an active Legal Counsel account.
    public function assignLegal(
        Request $request,
        string $id
    ): JsonResponse {
        $profile = $this->ensureIro($request);

        $validated = $request->validate([
            'legal_counsel_id' => [
                'required',
                'uuid',
                'exists:profiles,id',
            ],
        ]);

        $legalCounsel = Profile::query()
            ->whereKey($validated['legal_counsel_id'])
            ->where('role', Profile::ROLE_LEGAL_COUNSEL)
            ->where('is_active', true)
            ->first();

        if (!$legalCounsel) {
            throw ValidationException::withMessages([
                'legal_counsel_id' => 'Select an active Legal Counsel user.',
            ]);
        }

        $document = DB::transaction(function () use (
            $id,
            $legalCounsel,
            $profile
        ) {
            $document = $this->lockedDocument($id);

            if ($document->status !== Document::STATUS_LOGGED) {
                throw ValidationException::withMessages([
                    'status' => 'Only logged documents can be assigned.',
                ]);
            }

            $document->update([
                'assigned_legal_counsel' => $legalCounsel->id,
                'status' => Document::STATUS_UNDER_LEGAL_REVIEW,
                'legal_notes' => null,
            ]);
            $latestFile = $document->files()->whereNull('deleted_at')->latest('version')->first();
            AuditLog::query()->create([
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'document_file_id' => $latestFile?->id,
                'action' => 'iro_admin.document.assigned_to_legal',
                'metadata' => [
                    'previous_status' => Document::STATUS_LOGGED,
                    'new_status' => Document::STATUS_UNDER_LEGAL_REVIEW,
                    'document_version' => $latestFile?->version,
                    'destination' => ['type' => 'legal_counsel', 'id' => $legalCounsel->id, 'name' => $legalCounsel->full_name],
                ],
            ]);

            return $document->refresh();
        });

        return $this->documentResponse(
            'Document assigned to Legal Counsel.',
            $document
        );
    }

    // Returns a logged document to its owner for revision.
    public function returnFromAdminReview(Request $request, string $id): JsonResponse
    {
        $profile = $this->ensureIroAdmin($request);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $document = DB::transaction(function () use ($id, $profile, $validated) {
            $document = $this->lockedDocument($id);
            $this->requireLoggedAdminReview($document);
            $previousStatus = $document->status;
            $document->update([
                'status' => Document::STATUS_CORRECTIONS_NEEDED,
                'assigned_legal_counsel' => null,
            ]);
            $this->logAdminReviewDecision(
                $document,
                $profile,
                'iro_admin.review.returned_for_revision',
                $previousStatus,
                Document::STATUS_CORRECTIONS_NEEDED,
                [
                    'reason' => isset($validated['reason'])
                        ? trim($validated['reason'])
                        : null,
                    'destination' => $this->ownershipMetadata($document),
                ]
            );
            return $document->refresh();
        });

        return $this->documentResponse('Document returned for revision.', $document);
    }

    // Validates IRO review and routes the document to Legal Counsel.
    public function validateAndRouteToLegal(Request $request, string $id): JsonResponse
    {
        $profile = $this->ensureIroAdmin($request);
        $validated = $request->validate([
            'legal_counsel_id' => ['required', 'uuid', 'exists:profiles,id'],
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);
        $legalCounsel = Profile::query()
            ->whereKey($validated['legal_counsel_id'])
            ->where('role', Profile::ROLE_LEGAL_COUNSEL)
            ->where('is_active', true)
            ->first();
        if (!$legalCounsel) {
            throw ValidationException::withMessages(['legal_counsel_id' => 'Select an active Legal Counsel user.']);
        }

        $document = DB::transaction(function () use ($id, $profile, $validated, $legalCounsel) {
            $document = $this->lockedDocument($id);
            $this->requireValidatableAdminReview($document);
            $previousStatus = $document->status;
            $document->update([
                'status' => Document::STATUS_UNDER_LEGAL_REVIEW,
                'assigned_legal_counsel' => $legalCounsel->id,
                'legal_notes' => null,
            ]);
            $this->logAdminReviewDecision(
                $document,
                $profile,
                'iro_admin.review.validated_and_routed_to_legal',
                $previousStatus,
                Document::STATUS_UNDER_LEGAL_REVIEW,
                [
                    'comments' => isset($validated['comments']) ? trim($validated['comments']) : null,
                    'destination' => ['type' => 'legal_counsel', 'id' => $legalCounsel->id, 'name' => $legalCounsel->full_name],
                ]
            );
            return $document->refresh();
        });

        return $this->documentResponse('IRO Admin review validated and routed to Legal Counsel.', $document);
    }

    // Releases Legal's correction request to the originating department.
    public function routeLegalCorrectionToDepartment(
        Request $request,
        string $id
    ): JsonResponse {
        $profile = $this->ensureIroAdmin($request);

        $document = DB::transaction(function () use ($id, $profile) {
            $document = $this->lockedDocument($id);

            if ($document->status !== Document::STATUS_CORRECTION_REQUIRED) {
                throw ValidationException::withMessages([
                    'status' => 'Only legal correction requests awaiting IRO Admin can be routed to the department.',
                ]);
            }

            if ($this->isIroAdminCreated($document)) {
                throw ValidationException::withMessages([
                    'status' => 'IRO Admin-created documents must be reviewed directly and cannot be routed to a department.',
                ]);
            }

            $previousStatus = $document->status;
            $document->update([
                'status' => Document::STATUS_CORRECTIONS_NEEDED,
            ]);

            $this->logAdminReviewDecision(
                $document,
                $profile,
                'iro_admin.legal_correction.routed_to_department',
                $previousStatus,
                Document::STATUS_CORRECTIONS_NEEDED,
                ['destination' => $this->ownershipMetadata($document)]
            );

            return $document->refresh();
        });

        return $this->documentResponse(
            'Legal correction request routed to the department.',
            $document
        );
    }

    // Ensures a document is in the normal IRO review state.
    private function requireLoggedAdminReview(Document $document): void
    {
        if ($document->status !== Document::STATUS_LOGGED) {
            throw ValidationException::withMessages([
                'status' => 'Only logged documents awaiting IRO Admin review can be processed.',
            ]);
        }
    }

    // Accepts normal logged reviews and direct IRO correction reviews.
    private function requireValidatableAdminReview(Document $document): void
    {
        if (
            $document->status !== Document::STATUS_LOGGED &&
            !(
                $document->status === Document::STATUS_CORRECTION_REQUIRED &&
                $this->isIroAdminCreated($document)
            )
        ) {
            throw ValidationException::withMessages([
                'status' => 'Only documents awaiting direct IRO Admin review can be validated.',
            ]);
        }
    }

    // Stores an IRO decision with its status change and document version.
    private function logAdminReviewDecision(
        Document $document,
        Profile $profile,
        string $action,
        string $previousStatus,
        string $newStatus,
        array $metadata
    ): void {
        $latestFile = $document->files()->whereNull('deleted_at')->latest('version')->first();
        AuditLog::query()->create([
            'actor_id' => $profile->id,
            'document_id' => $document->id,
            'document_file_id' => $latestFile?->id,
            'action' => $action,
            'metadata' => [
                ...$metadata,
                'previous_status' => $previousStatus,
                'new_status' => $newStatus,
                'reviewer' => ['id' => $profile->id, 'name' => $profile->full_name, 'role' => $profile->role],
                'document_version' => $latestFile?->version,
                'annotation_count' => AuditLog::query()->where('document_id', $document->id)->where('action', 'document_file.annotated')->count(),
                'decided_at' => now()->toISOString(),
            ],
        ]);
    }

    // Reassigns a document to counsel, a department, or a partner.
    public function reassignLegal(
        Request $request,
        string $id
    ): JsonResponse {
        $profile = $this->ensureIro($request);

        $validated = $request->validate([
            'destination_type' => [
                'required',
                'string',
                'in:department,partner,legal_counsel',
            ],
            'destination_id' => [
                'nullable',
                'uuid',
            ],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $document = DB::transaction(function () use (
            $id,
            $profile,
            $validated
        ) {
            $document = $this->lockedDocument($id);

            if (
                in_array($document->status, [
                    Document::STATUS_ARCHIVED,
                ], true)
            ) {
                throw ValidationException::withMessages([
                    'status' => 'Finalized or archived documents cannot be reassigned.',
                ]);
            }

            $destination = $this->findValidDestination(
                $document,
                $validated['destination_type'],
                $validated['destination_id'] ?? null
            );

            if (!$destination) {
                throw ValidationException::withMessages([
                    'destination' => 'Select a valid involved reassignment destination.',
                ]);
            }

            $currentAssignment = $this->currentAssignment($document);

            if ($currentAssignment['key'] === $destination['key']) {
                throw ValidationException::withMessages([
                    'destination' => 'Select a different reassignment destination.',
                ]);
            }

            if ($destination['type'] === 'legal_counsel') {
                $document->update([
                    'assigned_legal_counsel' => $destination['id'],
                    'status' => Document::STATUS_UNDER_LEGAL_REVIEW,
                ]);
            } else {
                $document->update([
                    'assigned_legal_counsel' => null,
                    'status' => Document::STATUS_CORRECTIONS_NEEDED,
                ]);
            }

            AuditLog::query()->create([
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'action' => 'iro_admin.document.reassigned',
                'metadata' => [
                    'tracking_number' => $document->tracking_number,
                    'previous_destination' => $currentAssignment,
                    'new_destination' => $destination,
                    'reason' => trim($validated['reason']),
                ],
            ]);

            return $document->refresh();
        });

        return $this->documentResponse(
            'Document reassigned successfully.',
            $document
        );
    }

    // Archives an approved document without deleting related records.
    public function archive(
        Request $request,
        string $id
    ): JsonResponse {
        $profile = $this->ensureIro($request);

        $document = DB::transaction(function () use ($id, $profile) {
            $document = $this->lockedDocument($id);

            if ($document->status !== Document::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'status' => 'Only approved documents pending archival can be archived.',
                ]);
            }

            $document->update([
                'status' => Document::STATUS_ARCHIVED,
                'archived_at' => now(),
                'archived_by' => $profile->id,
            ]);
            AuditLog::query()->create([
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'action' => 'iro_admin.document.archived',
                'metadata' => [
                    'previous_status' => Document::STATUS_APPROVED,
                    'new_status' => Document::STATUS_ARCHIVED,
                    'acted_at' => now()->toISOString(),
                ],
            ]);

            return $document->refresh();
        });

        return $this->documentResponse(
            'Document archived successfully.',
            $document
        );
    }

    // Restores an archived document to the approved pending-archive state.
    public function unarchive(
        Request $request,
        string $id
    ): JsonResponse {
        $profile = $this->ensureIro($request);

        $document = DB::transaction(function () use ($id, $profile) {
            $document = $this->lockedDocument($id);

            if ($document->status !== Document::STATUS_ARCHIVED) {
                throw ValidationException::withMessages([
                    'status' => 'Only archived documents can be unarchived.',
                ]);
            }

            $document->update([
                'status' => Document::STATUS_APPROVED,
                'archived_at' => null,
                'archived_by' => null,
            ]);

            AuditLog::query()->create([
                'actor_id' => $profile->id,
                'document_id' => $document->id,
                'action' => 'iro_admin.document.unarchived',
                'metadata' => [
                    'previous_status' => Document::STATUS_ARCHIVED,
                    'new_status' => Document::STATUS_APPROVED,
                    'restored_status' => Document::STATUS_APPROVED,
                    'acted_at' => now()->toISOString(),
                ],
            ]);

            return $document->refresh();
        });

        return $this->documentResponse(
            'Document unarchived successfully.',
            $document
        );
    }

    // Builds the filtered, paginated document response used by IRO lists.
    private function documents(
        string $message,
        Request $request,
        string $orderColumn,
        ?array $statuses = null,
        ?Profile $profile = null,
        bool $adminReviewQueue = false,
        bool $includeStaffTitle = false,
        bool $supportsViewTracking = false,
        bool $supportsTitleFilter = false
    ): JsonResponse {
        $profile ??= $this->ensureIro($request);
        $options = Pagination::options(
            $request,
            ['submitted_at', 'updated_at', 'tracking_number', 'status'],
            $orderColumn,
            $adminReviewQueue
                ? [...Document::workflowStatuses(), 'Revised']
                : Document::workflowStatuses()
        );
        $filterRules = [
            'document_type' => [
                'nullable',
                Rule::in(['MOA', 'MOU']),
            ],
            'department' => ['nullable', 'string', 'max:100'],
            'partnership_scope' => [
                'nullable',
                Rule::in(['Local', 'International']),
            ],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ];

        if ($supportsTitleFilter) {
            $filterRules['title'] = ['nullable', 'string', 'max:255'];
        }

        $filters = $request->validate($filterRules);
        $operator = Pagination::searchOperator();

        $query = Document::query()
            ->with('department')
            ->when(
                $profile->role === Profile::ROLE_IRO_ADMIN,
                fn ($query) => $query->with([
                    'legalCounsel',
                    'latestReassignment',
                    'submitter',
                ])
            )
            ->when(
                $adminReviewQueue,
                fn ($query) => $query->withExists([
                    'auditLogs as has_admin_revision' => fn ($auditQuery) =>
                        $auditQuery->where(
                            'action',
                            'iro_admin.review.returned_for_revision'
                        ),
                ])
            )
            ->when(
                $supportsViewTracking,
                fn ($query) => $query->withExists([
                    'auditLogs as viewed' => fn ($auditQuery) =>
                        $auditQuery
                            ->where('action', 'document.viewed')
                            ->where('actor_id', $profile->id),
                ])
            )
            ->when(
                $options['search'] !== '',
                function ($query) use (
                    $options,
                    $operator,
                    $profile,
                    $includeStaffTitle
                ) {
                    $query->where(function ($builder) use (
                        $options,
                        $operator,
                        $profile,
                        $includeStaffTitle
                    ) {
                        $builder->where(
                            'tracking_number',
                            $operator,
                            "%{$options['search']}%"
                        );

                        $builder
                            ->orWhere('title', $operator, "%{$options['search']}%")
                            ->orWhere('partner_institution', $operator, "%{$options['search']}%");

                        $builder->orWhereHas(
                            'department',
                            fn ($departmentQuery) => $departmentQuery
                                ->where('code', $operator, "%{$options['search']}%")
                                ->orWhere('name', $operator, "%{$options['search']}%")
                        );
                    });
                }
            )
            ->when(
                $supportsTitleFilter && ($filters['title'] ?? null),
                fn ($query) => $query->where(
                    'title',
                    $operator,
                    "%{$filters['title']}%"
                )
            )
            ->when(
                $options['status'] && (
                    !$adminReviewQueue ||
                    !in_array($options['status'], [
                        Document::STATUS_LOGGED,
                        'Revised',
                    ], true)
                ),
                fn ($query) => $query->where('status', $options['status'])
            )
            ->when(
                $adminReviewQueue && $options['status'] === 'Revised',
                fn ($query) => $query->whereHas(
                    'auditLogs',
                    fn ($auditQuery) => $auditQuery->where(
                        'action',
                        'iro_admin.review.returned_for_revision'
                    )
                )
            )
            ->when(
                $adminReviewQueue && $options['status'] === Document::STATUS_LOGGED,
                fn ($query) => $query->whereDoesntHave(
                    'auditLogs',
                    fn ($auditQuery) => $auditQuery->where(
                        'action',
                        'iro_admin.review.returned_for_revision'
                    )
                )
            )
            ->when(
                $filters['partnership_scope'] ?? null,
                fn ($query) => $query->where(
                    'partnership_scope',
                    $filters['partnership_scope']
                )
            )
            ->when(
                $filters['document_type'] ?? null,
                fn ($query) => $query->where(
                    'document_type',
                    $filters['document_type']
                )
            )
            ->when(
                $filters['department'] ?? null,
                fn ($query) => $query->whereHas(
                    'department',
                    fn ($departmentQuery) => $departmentQuery
                        ->where('code', $filters['department'])
                        ->orWhere('name', $filters['department'])
                )
            )
            ->when(
                $filters['date_from'] ?? null,
                fn ($query) => $query->whereDate(
                    'submitted_at',
                    '>=',
                    $filters['date_from']
                )
            )
            ->when(
                $filters['date_to'] ?? null,
                fn ($query) => $query->whereDate(
                    'submitted_at',
                    '<=',
                    $filters['date_to']
                )
            )
            ->orderBy($options['sort'], $options['direction']);

        if ($statuses !== null) {
            $query->whereIn('status', $statuses);
        }

        $statistics = [
            'active' => (clone $query)
                ->where('status', '!=', Document::STATUS_ARCHIVED)
                ->count(),
            'submitted' => (clone $query)
                ->where('status', Document::STATUS_SUBMITTED)
                ->count(),
            'pending' => (clone $query)
                ->whereIn('status', [
                    Document::STATUS_SUBMITTED,
                    Document::STATUS_LOGGED,
                    Document::STATUS_UNDER_LEGAL_REVIEW,
                    Document::STATUS_CORRECTIONS_NEEDED,
                ])
                ->count(),
            'older_than_three_days' => (clone $query)
                ->where('submitted_at', '<', now()->subDays(3))
                ->count(),
            'status_older_than_three_days' => (clone $query)
                ->where('updated_at', '<', now()->subDays(3))
                ->count(),
        ];

        $documents = $query->paginate(
            $options['per_page'],
            ['*'],
            'page',
            $options['page']
        );

        $items = $documents
            ->map(fn (Document $document): array =>
                $this->payloadFor(
                    $profile,
                    $document,
                    $adminReviewQueue,
                    $includeStaffTitle,
                    $supportsViewTracking
                )
            )
            ->values();

        return $this->success(
            $message,
            $items,
            [
                'documents' => $items,
                'meta' => Pagination::meta($documents),
                'statistics' => $statistics,
            ]
        );
    }

    // Adds IRO-specific workflow fields to the base document payload.
    private function payloadFor(
        Profile $profile,
        Document $document,
        bool $adminReviewQueue = false,
        bool $includeStaffTitle = false,
        bool $supportsViewTracking = false
    ): array
    {
        return [
            ...$this->iroPayload($document),
            ...($adminReviewQueue ? [
                'created_by' => $this->creatorPayload($document),
            ] : []),
            'can_edit_engagement' =>
                $profile->role === Profile::ROLE_IRO_ADMIN &&
                $this->canEditAdminEngagement($document),
            ...($adminReviewQueue ? [
                'review_status' => $document->has_admin_revision
                    ? 'Revised'
                    : Document::STATUS_LOGGED,
            ] : []),
            ...($supportsViewTracking ? [
                'viewed' => (bool) $document->viewed,
            ] : []),
            'current_assignment' => $this->currentAssignment($document),
            'reassignment_destinations' =>
                $this->reassignmentDestinations($document),
        ];
    }

    // Loads and locks a visible document before a workflow mutation.
    private function lockedDocument(string $id): Document
    {
        return Document::query()
            ->whereKey($id)
            ->whereNotIn('status', $this->hiddenIroStatuses())
            ->lockForUpdate()
            ->firstOrFail();
    }

    // Describes the department or profile that owns the document.
    private function ownershipMetadata(Document $document): array
    {
        $document->loadMissing('department');

        return [
            'submitted_by' => $document->submitted_by,
            'department_id' => $document->department_id,
            'department' => $document->department
                ? [
                    'id' => $document->department->id,
                    'code' => $document->department->code,
                    'name' => $document->department->name,
                ]
                : null,
        ];
    }

    // Returns a safe summary of the document creator.
    private function creatorPayload(Document $document): ?array
    {
        $document->loadMissing('submitter');

        return $document->submitter
            ? [
                'id' => $document->submitter->id,
                'full_name' => $document->submitter->full_name,
                'email' => $document->submitter->email,
                'role' => $document->submitter->role,
            ]
            : null;
    }

    // Checks whether the engagement was created directly by IRO Admin.
    private function isIroAdminCreated(Document $document): bool
    {
        $document->loadMissing('submitter');

        return $document->submitter?->role === Profile::ROLE_IRO_ADMIN;
    }

    // Rejects edits when the engagement is not owned or is already locked.
    private function requireEditableAdminEngagement(Document $document): void
    {
        if (!$this->canEditAdminEngagement($document)) {
            throw ValidationException::withMessages([
                'status' => 'This engagement cannot be edited at its current workflow stage or was not created by IRO Admin.',
            ]);
        }
    }

    // Reports whether the current workflow stage still permits IRO edits.
    private function canEditAdminEngagement(Document $document): bool
    {
        $document->loadMissing('submitter');

        return $document->submitter?->role === Profile::ROLE_IRO_ADMIN &&
            in_array($document->status, [
                Document::STATUS_SUBMITTED,
                Document::STATUS_LOGGED,
                Document::STATUS_CORRECTIONS_NEEDED,
            ], true);
    }

    // Wraps one document in the standard successful API response shape.
    private function documentResponse(
        string $message,
        Document $document
    ): JsonResponse {
        $payload = [
            ...$this->iroPayload($document),
            'current_assignment' => $this->currentAssignment($document),
            'reassignment_destinations' =>
                $this->reassignmentDestinations($document),
        ];

        return $this->success(
            $message,
            $payload,
            ['document' => $payload]
        );
    }

    // Builds valid department, partner, and Legal Counsel destinations.
    private function reassignmentDestinations(Document $document): array
    {
        if (
            in_array($document->status, [
                Document::STATUS_ARCHIVED,
            ], true)
        ) {
            return [];
        }

        $document->loadMissing('department');
        $destinations = [];

        if ($document->department) {
            $destinations[] = [
                'key' => 'department:'.$document->department->id,
                'type' => 'department',
                'id' => $document->department->id,
                'label' => $this->departmentLabel($document->department),
                'category' => 'Department',
            ];
        }

        $partnerDepartment = $this->partnerDepartment($document);

        if (
            $partnerDepartment &&
            $partnerDepartment->id !== $document->department_id
        ) {
            $destinations[] = [
                'key' => 'department:'.$partnerDepartment->id,
                'type' => 'department',
                'id' => $partnerDepartment->id,
                'label' => $this->departmentLabel($partnerDepartment),
                'category' => 'Department',
            ];
        } elseif ($document->partner_institution) {
            $destinations[] = [
                'key' => 'partner:'.sha1($document->partner_institution),
                'type' => 'partner',
                'id' => null,
                'label' => $document->partner_institution,
                'category' => $this->partnerCategory($document),
                'email' => $document->partner_email,
            ];
        }

        $this->activeLegalCounsel()
            ->each(function (Profile $legalCounsel) use (&$destinations) {
                $destinations[] = [
                    'key' => 'legal_counsel:'.$legalCounsel->id,
                    'type' => 'legal_counsel',
                    'id' => $legalCounsel->id,
                    'label' => $legalCounsel->full_name ?: $legalCounsel->email,
                    'category' => 'Legal Counsel',
                    'email' => $legalCounsel->email,
                ];
            });

        $current = $this->currentAssignment($document);

        return collect($destinations)
            ->unique('key')
            ->reject(fn (array $destination): bool =>
                $destination['key'] === $current['key']
            )
            ->values()
            ->all();
    }

    // Matches the requested destination against the allowed choices.
    private function findValidDestination(
        Document $document,
        string $type,
        ?string $id
    ): ?array {
        return collect($this->reassignmentDestinations($document))
            ->first(fn (array $destination): bool =>
                $destination['type'] === $type &&
                ($destination['id'] ?? null) === $id
            );
    }

    // Returns workflow stages intentionally hidden from IRO document lists.
    private function hiddenIroStatuses(): array
    {
        return [
            Document::STATUS_PENDING_NOTARIZATION,
            Document::STATUS_NOTARIZED,
        ];
    }

    // Adds IRO editability and formatted notarization data to a document.
    private function iroPayload(Document $document): array
    {
        $payload = DocumentPayload::make($document);

        unset(
            $payload['notarial_reference_number'],
            $payload['notarization_date'],
            $payload['notary_signature_code']
        );

        return $payload;
    }

    // Resolves the latest recorded destination or original Legal assignee.
    private function currentAssignment(Document $document): array
    {
        $document->loadMissing(['legalCounsel', 'latestReassignment']);
        $latestReassignment = $document->latestReassignment;

        $destination = $latestReassignment?->metadata['new_destination'] ?? null;

        if (is_array($destination) && isset($destination['key'])) {
            return $destination;
        }

        if ($document->assigned_legal_counsel) {
            $legalCounsel = $document->legalCounsel;

            return [
                'key' => 'legal_counsel:'.$document->assigned_legal_counsel,
                'type' => 'legal_counsel',
                'id' => $document->assigned_legal_counsel,
                'label' => $legalCounsel?->full_name ?: 'Legal Counsel',
                'category' => 'Legal Counsel',
                'email' => $legalCounsel?->email,
            ];
        }

        return [
            'key' => 'none',
            'type' => 'none',
            'id' => null,
            'label' => 'Not assigned',
            'category' => 'Workflow',
        ];
    }

    // Resolves a partner institution to a known internal department.
    private function partnerDepartment(Document $document): ?Department
    {
        if (!$document->partner_institution) {
            return null;
        }

        return $this->departments()
            ->first(function (Department $department) use ($document): bool {
                $partner = strtolower($document->partner_institution);

                return str_contains($partner, strtolower($department->code)) ||
                    str_contains($partner, strtolower($department->name));
            });
    }

    // Loads and caches active Legal Counsel assignment options.
    private function activeLegalCounsel(): Collection
    {
        return $this->activeLegalCounsel ??= Profile::query()
            ->where('role', Profile::ROLE_LEGAL_COUNSEL)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get();
    }

    // Loads and caches departments used for destination matching.
    private function departments(): Collection
    {
        return $this->departments ??= Department::query()->get();
    }

    // Formats a department as code followed by name.
    private function departmentLabel(Department $department): string
    {
        return "{$department->code} - {$department->name}";
    }

    // Classifies an external partner as local or international.
    private function partnerCategory(Document $document): string
    {
        $email = strtolower((string) $document->partner_email);

        if ($email && !str_ends_with($email, '.ph')) {
            return 'International Partner';
        }

        return 'Local Partner';
    }

    // Retrieves the authenticated profile attached by auth middleware.
    private function ensureIro(Request $request): Profile
    {
        $profile = $request->attributes->get(
            'authenticated_profile'
        );

        if (!$profile) {
            abort(403, 'IRO Admin access is required.');
        }

        return $profile;
    }

    // Confirms that the authenticated profile is specifically IRO Admin.
    private function ensureIroAdmin(Request $request): Profile
    {
        $profile = $this->ensureIro($request);

        if ($profile->role !== Profile::ROLE_IRO_ADMIN) {
            abort(403, 'IRO Admin access is required.');
        }

        return $profile;
    }

    // Produces the common successful JSON response structure.
    private function success(
        string $message,
        mixed $data,
        array $extra = []
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            ...$extra,
        ]);
    }
}
