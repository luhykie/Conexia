// [FEATURE: Shared/Utility] - provides shared application infrastructure and reusable interface behavior.
import React from "react";
import { Eye } from "lucide-react";
import { useNavigate } from "react-router-dom";

import { DataTable } from "../../../components/DataTable";
import { PageTitle } from "../../../components/PageTitle";
import { Panel } from "../../../components/Panel";
import { DocumentChat } from "../../../components/DocumentChat";
import { getDepartments } from "../../../services/departmentService";
import {
  updateIroEngagement,
} from "../../../services/iroAdminService";
import { getIroStatusDocuments } from "../../../services/iroDocumentService";
import { reportClientError } from "../../../utils/reportClientError";
import {
  documentTableHeaders,
  documentTableValues,
  iroDocumentTableFilterDefinitions,
} from "../../../utils/documentTable";
import "./Page.css";

// Displays, inspects, and edits the IRO engagement registry.
export default function IroAdminEngagementsPage() {
  const navigate = useNavigate();
  const [documents, setDocuments] = React.useState([]);
  const [selectedDocument, setSelectedDocument] = React.useState(null);
  const [loading, setLoading] = React.useState(true);
  const [error, setError] = React.useState("");
  const [page, setPage] = React.useState(1);
  const [meta, setMeta] = React.useState(null);
  const [editForm, setEditForm] = React.useState(null);
  const [editFile, setEditFile] = React.useState(null);
  const [departments, setDepartments] = React.useState([]);
  const [saving, setSaving] = React.useState(false);
  const [editError, setEditError] = React.useState("");
  const [partnerEmailError, setPartnerEmailError] = React.useState("");

  // Closes the details drawer and clears edit state.
  function closeDetails() {
    if (saving) return;
    setSelectedDocument(null);
    setEditForm(null);
    setEditFile(null);
    setEditError("");
    setPartnerEmailError("");
  }

  // Starts editing when the selected IRO engagement is eligible.
  async function startEditing(document) {
    if (!document.can_edit_engagement) return;

    setSelectedDocument(document);
    setEditForm(editableEngagement(document));
    setEditFile(null);
    setEditError("");
    setPartnerEmailError("");

    if (!departments.length) {
      try {
        const response = await getDepartments({ per_page: 100 });
        setDepartments(response.data ?? response.departments ?? []);
      } catch (requestError) {
        reportClientError("Unable to load responsible offices:", requestError);
        setEditError(requestError.message);
      }
    }
  }

  // Updates the changed metadata field and clears resolved errors.
  function updateEditForm(event) {
    const { name, value } = event.target;
    setEditForm((current) => ({ ...current, [name]: value }));
    setEditError("");
    if (name === "partner_email" && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim())) {
      setPartnerEmailError("");
    }
  }

  // Saves metadata and an optional replacement agreement file.
  async function saveEngagement(event) {
    event.preventDefault();
    if (!selectedDocument || !editForm || saving) return;

    if (!editForm.partner_email.trim()) {
      setPartnerEmailError("Institution/Partnership Office Email is required.");
      return;
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(editForm.partner_email.trim())) {
      setPartnerEmailError("Please enter a valid institution/partnership office email.");
      return;
    }

    setSaving(true);
    setEditError("");
    try {
      const response = await updateIroEngagement(
        selectedDocument.id,
        {
          ...editForm,
          department_id: editForm.department_id,
        },
        editFile,
      );
      const updated = response.document ?? response.data;
      setDocuments((current) => current.map((document) =>
        document.id === updated.id ? updated : document));
      setSelectedDocument(null);
      setEditForm(null);
      setEditFile(null);
    } catch (requestError) {
      reportClientError("Unable to update engagement:", requestError);
      setEditError(requestError.message);
    } finally {
      setSaving(false);
    }
  }

  React.useEffect(() => {
    let active = true;

    // Loads the filtered page of engagement records.
    async function loadEngagements() {
      setLoading(true);
      setError("");

      try {
        const response = await getIroStatusDocuments({
          page,
        });
        const loadedDocuments = (response.documents ?? response.data ?? [])
          .filter((document) => document.status !== "Archived");

        if (active) {
          setDocuments(loadedDocuments);
          setMeta(response.meta ?? null);
          setSelectedDocument((current) => {
            if (!current) return null;
            return loadedDocuments.find((document) => document.id === current.id) || null;
          });
        }
      } catch (requestError) {
        reportClientError("Unable to load engagements:", requestError);

        if (active) {
          setError(requestError.message);
          setDocuments([]);
          setSelectedDocument(null);
        }
      } finally {
        if (active) setLoading(false);
      }
    }

    loadEngagements();

    return () => {
      active = false;
    };
  }, [page]);

  React.useEffect(() => {
    if (!selectedDocument) return undefined;

    // Allows Escape to close the details drawer safely.
    function closeOnEscape(event) {
      if (event.key === "Escape" && !saving) closeDetails();
    }

    window.addEventListener("keydown", closeOnEscape);
    return () => window.removeEventListener("keydown", closeOnEscape);
  }, [selectedDocument, saving]);

  const rows = documents.map((document) => [
    ...documentTableValues(document),
    document.status || "-",
    <div className="table-actions" key={document.id}>
      <button
        type="button"
        className="table-action table-action--icon"
        aria-label={`View engagement ${document.tracking_number || "record"}`}
        title="View engagement"
        onClick={() => navigate(`/app/log-review/${document.id}?view=engagement`, { state: { engagement: document } })}
      >
        <Eye size={16} aria-hidden="true" />
      </button>
    </div>,
  ]);

  return (
    <section className="page iro-admin-page iro-admin-engagements-page">
      <div className="engagement-registry-content">
        <PageTitle
          title="Partner Engagements"
          subtitle="Global view of institutional partnerships."
        />

        <Panel title="Engagement Registry">
          {loading && <p className="panel-state" role="status">Loading engagement records...</p>}
          {error && <p className="auth-error">{error}</p>}
          {!loading && !error && rows.length === 0 && (
            <p>No engagement records are available.</p>
          )}
          {!loading && !error && rows.length > 0 && (
            <DataTable
              headers={[...documentTableHeaders, "Action"]}
              rows={rows}
              meta={meta}
              onPageChange={setPage}
              columnClasses={[
                "",
                "",
                "",
                "",
                "iro-engagements-column--center",
                "iro-engagements-column--center",
                "iro-engagements-column--status",
                "",
              ]}
              statusColumnIndex={6}
              filterDefinitions={iroDocumentTableFilterDefinitions}
            />
          )}
        </Panel>
      </div>

      {selectedDocument && (
        <>
        <div
          className="engagement-detail-backdrop"
          role="presentation"
          onClick={closeDetails}
        >
          <section
            className="engagement-detail-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="engagement-detail-title"
            onClick={(event) => event.stopPropagation()}
          >
            <header className="engagement-detail-header">
              <div>
                <span className="badge">Partner Record</span>
                <h2 id="engagement-detail-title">
                  {selectedDocument.partner_institution || "Engagement Details"}
                </h2>
              </div>
              <button
                type="button"
                className="engagement-detail-close"
                aria-label="Close engagement details"
                disabled={saving}
                onClick={closeDetails}
              >
                ×
              </button>
            </header>

              <form className="engagement-edit-form" onSubmit={saveEngagement}>
                <div className="engagement-detail-body">
                <div className="engagement-edit-grid">
                  <EditField label="Document Title">
                    <input name="title" value={editForm.title} onChange={updateEditForm} required maxLength={255} />
                  </EditField>
                  <EditField label="Document Type">
                    <select name="document_type" value={editForm.document_type} onChange={updateEditForm} required>
                      <option value="MOA">MOA</option><option value=""></option><option value=""></option>
                    </select>
                  </EditField>
                  <EditField label="Partnership Type">
                    <select name="partnership_type" value={editForm.partnership_type} onChange={updateEditForm} required>
                      <option value="New Partnership">New Partnership</option><option value="Renewal">Renewal</option>
                    </select>
                  </EditField>
                  <EditField label="Partnership Scope">
                    <select name="partnership_scope" value={editForm.partnership_scope} onChange={updateEditForm} required>
                      <option value="Local">Local</option><option value="International">International</option>
                    </select>
                  </EditField>
                  <EditField label="Responsible Office">
                    <select name="department_id" value={editForm.department_id} onChange={updateEditForm} required>
                      <option value="">Select responsible office</option>
                      {departments.map((department) => (
                        <option key={department.id} value={department.id}>{departmentLabel(department)}</option>
                      ))}
                    </select>
                  </EditField>
                  <h3 className="engagement-edit-section-title">Partner Institution</h3>
                  <EditField label="Partner Institution">
                    <input name="partner_institution" value={editForm.partner_institution} onChange={updateEditForm} required maxLength={255} />
                  </EditField>
                  <EditField label="Institution/Partnership Office Email" error={partnerEmailError}>
                    <input name="partner_email" type="email" value={editForm.partner_email} onChange={updateEditForm} required maxLength={255} />
                  </EditField>
                  <h3 className="engagement-edit-section-title">Primary Partner Contact</h3>
                  <EditField label="Contact Person">
                    <input name="contact_person" value={editForm.contact_person} onChange={updateEditForm} required maxLength={255} />
                  </EditField>
                  <EditField label="Position">
                    <input name="contact_position" value={editForm.contact_position} onChange={updateEditForm} maxLength={255} />
                  </EditField>
                  <EditField label="Direct Email">
                    <input name="contact_email" type="email" value={editForm.contact_email} onChange={updateEditForm} required maxLength={255} />
                  </EditField>
                  <EditField label="Country Code / Contact Number">
                    <input name="contact_number" type="tel" value={editForm.contact_number} onChange={updateEditForm} maxLength={100} />
                  </EditField>
                  <EditField label="Description / Purpose" wide>
                    <textarea name="description" value={editForm.description} onChange={updateEditForm} maxLength={2000} rows={5} />
                  </EditField>
                  <EditField label="Revised Agreement Document (optional)" wide>
                    <input type="file" accept=".pdf,.docx,.odt" onChange={(event) => setEditFile(event.target.files?.[0] ?? null)} />
                    <small>The existing agreement is preserved. A selected file is saved as the next document version.</small>
                  </EditField>
                </div>
                {editError && <p className="auth-error">{editError}</p>}
                </div>
                <footer className="engagement-detail-footer">
                  <button type="button" className="outline" disabled={saving} onClick={closeDetails}>
                    Cancel
                  </button>
                  <button className="primary" type="submit" disabled={saving}>
                    {saving ? "Saving..." : "Save Changes"}
                  </button>
                </footer>
              </form>
          </section>
        </div>
        <DocumentChat documentId={selectedDocument.id} variant="drawer" />
        </>
      )}
    </section>
  );
}

// Wraps an editable engagement control with its label and error.
function EditField({ label, wide = false, error = "", children }) {
  return (
    <label className={wide ? "engagement-edit-field engagement-edit-field--wide" : "engagement-edit-field"}>
      <span>{label}</span>
      {children}
      {error && <span className="field-error">{error}</span>}
    </label>
  );
}

// Converts document data into the engagement edit-form shape.
function editableEngagement(document) {
  return {
    title: document.title ?? "",
    document_type: document.document_type ?? "MOA",
    partnership_type: document.partnership_type ?? "New Partnership",
    partnership_scope: document.partnership_scope ?? "Local",
    department_id: document.department_id ?? "",
    partner_institution: document.partner_institution ?? "",
    partner_email: document.partner_email ?? "",
    description: submittedDescription(document.description) ?? "",
    contact_person: document.contact_person ?? "",
    contact_position: document.contact_position ?? "",
    contact_email: document.contact_email ?? "",
    contact_number: document.contact_number ?? "",
  };
}

// Checks whether a detail value should be displayed.
function hasValue(value) {
  return value !== null && value !== undefined && String(value).trim() !== "";
}

// Formats a department code and name for display.
function departmentLabel(department) {
  if (!department) return undefined;
  if (department.code && department.name) return `${department.code} - ${department.name}`;
  return department.code || department.name;
}

// Extracts the free-text description from submitted form content.
function submittedDescription(description) {
  if (!hasValue(description)) return undefined;

  const structuredLines = submittedFormLines(description);
  if (structuredLines.length < 4) return description;

  const purpose = String(description).split(/\r?\n/).filter((line) => {
    const separator = line.indexOf(":");
    if (separator < 0) return true;

    const label = line.slice(0, separator).trim().toLowerCase();
    return !submittedFormLabels[label];
  }).join("\n").trim();

  return purpose || undefined;
}

// Splits stored submission text into trimmed non-empty lines.
function submittedFormLines(description) {
  if (!hasValue(description)) return [];

  return String(description).split(/\r?\n/).filter((line) => {
    const separator = line.indexOf(":");
    if (separator < 0) return false;

    const label = line.slice(0, separator).trim().toLowerCase();
    return Boolean(submittedFormLabels[label]);
  });
}

const submittedFormLabels = {
  "submission type": "submissionType",
  "partner classification": "partnerClassification",
  "requesting office/department": "requestingOffice",
  "contact person": "contactPerson",
  position: "position",
  "email address": "emailAddress",
  "contact number": "contactNumber",
  "requested completion date": "requestedCompletionDate",
  "urgency level": "urgencyLevel",
};
