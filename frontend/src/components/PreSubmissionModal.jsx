// [FEATURE: IRO Admin Workflow] - supports document intake, file handling, and administrative workflow processing.
import React from "react";
import { ArrowLeft, ArrowRight, FilePlus2, X } from "lucide-react";
import { getCountries, getCountryCallingCode, parsePhoneNumberFromString, validatePhoneNumberLength } from "libphonenumber-js/max";
import { DepartmentSelect } from "./DepartmentSelect";
import { Dropzone } from "./SharedViews";
import "./PreSubmissionModal.css";

const initialAnswers = { agreementType: "MOA", submissionType: "new", partnerClassification: "local", departmentToDepartment: false, partnerDepartmentId: "", partnerInstitution: "", agreementTitle: "", requestingOffice: "", contactPerson: "", position: "", emailAddress: "", contactNumber: "", urgencyLevel: "standard" };
const stepLabels = ["Classification", "Partner Institution", "Requesting Office Information", "Attach Documents"];
const countryNames = new Intl.DisplayNames("en", { type: "region" });
const phoneCountries = getCountries().map((iso) => ({
  iso,
  name: countryNames.of(iso),
  code: getCountryCallingCode(iso),
})).sort((left, right) => left.name.localeCompare(right.name, "en"));

export function PreSubmissionModal({ open, onClose, onConfirm, account, loading = false }) {
  const [step, setStep] = React.useState(1);
  const [answers, setAnswers] = React.useState(initialAnswers);
  const [selectedFile, setSelectedFile] = React.useState(null);
  const [contactCountry, setContactCountry] = React.useState("PH");
  const [error, setError] = React.useState(null);
  React.useEffect(() => { if (open) setAnswers((current) => ({ ...current, requestingOffice: current.requestingOffice || account?.department || account?.departmentCode || account?.office || "", emailAddress: current.emailAddress || account?.email || "" })); }, [open, account]);
  function update(name, value) { setAnswers((current) => { const next = { ...current, [name]: value }; if (name === "partnerClassification" && value !== "local") { next.departmentToDepartment = false; next.partnerDepartmentId = ""; } if (name === "departmentToDepartment" && !value) next.partnerDepartmentId = ""; return next; }); setError(null); }
  function updateContactNumber(value) {
    if (!/^\d*$/.test(value)) return;
    if (value && (contactCountry === "PH" ? value.length > 10 : validatePhoneNumberLength(value, contactCountry) === "TOO_LONG")) return;
    update("contactNumber", value);
  }

  function contactNumberForSubmission() {
    const { contactNumber, departmentToDepartment } = answers;
    if (departmentToDepartment) return /^\d{7,15}$/.test(contactNumber) ? contactNumber : null;
    if (!/^\d+$/.test(contactNumber) || (contactCountry === "PH" && contactNumber.length !== 10)) return null;
    const phone = parsePhoneNumberFromString(contactNumber, contactCountry);
    return phone?.isValid() ? phone.number : null;
  }
  function next() {
    if (step === 2 && answers.departmentToDepartment && !answers.partnerDepartmentId) { setError({ field: "partnerDepartmentId", message: answers.partnerInstitution.trim() ? "Please select a valid registered department." : "Please select a partner department." }); return; }
    if (step === 2 && !answers.agreementTitle.trim()) { setError({ field: "agreementTitle", message: "Enter the document title." }); return; }
    if (step === 3 && (!answers.requestingOffice.trim() || !answers.contactPerson.trim() || !answers.position.trim() || !answers.emailAddress.trim() || !answers.contactNumber.trim())) { setError({ message: "Please complete all Requesting Office Information fields." }); return; }
    if (step === 3 && !isValidEmail(answers.emailAddress)) { setError({ field: "emailAddress", message: "Please enter a valid email address." }); return; }
    if (step === 3 && !contactNumberForSubmission()) { setError({ field: "contactNumber", message: "Please enter a valid contact number." }); return; }
    if (step === 4) {
      const message = draftFileError(selectedFile);
      if (message) {
        setError({ field: "attachment", message });
        return;
      }
      onConfirm({
        ...answers,
        contactNumber: contactNumberForSubmission(),
        agreementTitle: answers.agreementTitle.trim(),
        partnerInstitution: answers.departmentToDepartment ? answers.partnerInstitution : answers.agreementTitle.trim(),
      }, selectedFile);
      return;
    }
    setStep((current) => current + 1);
  }
  function selectDraft(file) {
    setSelectedFile(file);
    const message = file && draftFileError(file);
    setError(message ? { field: "attachment", message } : null);
  }
  function close() { if (!loading) { setStep(1); setSelectedFile(null); setError(null); onClose(); } }
  if (!open) return null;
  const fieldError = (name) => error?.field === name ? error.message : undefined;
  return <div className="pre-submission-overlay" role="presentation"><div className="pre-submission-modal pre-submission-modal--department" role="dialog" aria-modal="true" aria-labelledby="pre-submission-title">
    <div className="pre-submission-header"><div className="pre-submission-hero"><span className="pre-submission-icon"><FilePlus2 size={22} /></span><p className="pre-submission-step">Step {step} of {stepLabels.length} · {stepLabels[step - 1]}</p><h2 id="pre-submission-title">New Engagement</h2><p className="pre-submission-intro">Complete the required agreement information and attach the draft document.</p></div><button type="button" className="close-button" onClick={close} aria-label="Close" disabled={loading}><X size={20} /></button></div>
    <div className="pre-submission-content">
      {step === 1 && <><Field legend="What type of agreement are you initiating?"><OptionGroup name="agreementType" value={answers.agreementType} onChange={update} options={[["MOA", "MOA", "Memorandum of Agreement"], ["MOU", "MOU", "Memorandum of Understanding"]]} disabled={loading} /></Field><Field legend="Is this a new partnership or a renewal of an existing one?"><OptionGroup name="submissionType" value={answers.submissionType} onChange={update} options={[["new", "New Partnership"], ["renewal", "Renewal"]]} disabled={loading} /></Field><Field legend="Is the partner institution local or international?"><OptionGroup name="partnerClassification" value={answers.partnerClassification} onChange={update} options={[["local", "Local"], ["international", "International"]]} disabled={loading} /></Field></>}
      {step === 2 && (
        <Field legend="Partner Institution">
          {answers.partnerClassification === "local" && (
            <button type="button" className={`department-trigger ${answers.departmentToDepartment ? "is-active" : ""}`} role="switch" aria-checked={answers.departmentToDepartment} onClick={() => update("departmentToDepartment", !answers.departmentToDepartment)} disabled={loading}>
              <span><b>Department-to-Department</b><small>{answers.departmentToDepartment ? "Partner department required" : "Normal Local submission"}</small></span>
              <strong>{answers.departmentToDepartment ? "On" : "Off"}</strong>
            </button>
          )}
          {answers.departmentToDepartment && (
            <Input label="Partner Department" error={fieldError("partnerDepartmentId")}>
              <DepartmentSelect
                value={answers.partnerDepartmentId}
                ownDepartmentId={account?.departmentId || account?.department_id}
                disabled={loading}
                onChange={(event) => {
                  const departmentId = event.target.value;
                  const department = event.target.selectedOptions[0];
                  update("partnerDepartmentId", departmentId);
                  update("partnerInstitution", departmentId ? department.textContent : "");
                }}
              />
            </Input>
          )}
          <div className="pre-submission-grid">
            <Input label="Document Title" error={fieldError("agreementTitle")} wide>
              <input value={answers.agreementTitle} onChange={(event) => update("agreementTitle", event.target.value)} disabled={loading} placeholder={`e.g. ${answers.agreementType} on Student Internship Program`} />
            </Input>
          </div>
        </Field>
      )}
      {step === 3 && (
        <Field legend="Requesting Office Information">
          <div className="pre-submission-grid">
            <Label text="Office / Department" value={answers.requestingOffice} onChange={(value) => update("requestingOffice", value)} disabled={loading} />
            <Label text="Contact Person" value={answers.contactPerson} onChange={(value) => update("contactPerson", value)} disabled={loading} />
            <Label text="Position" value={answers.position} onChange={(value) => update("position", value)} disabled={loading} />
            <Label text="Email Address" type="email" value={answers.emailAddress} onChange={(value) => update("emailAddress", value)} disabled={loading} error={fieldError("emailAddress")} />
            <Input label="Contact Number" error={fieldError("contactNumber")} wide={answers.departmentToDepartment}>
              {answers.departmentToDepartment ? (
                <input type="tel" inputMode="numeric" pattern="[0-9]{7,15}" maxLength={15} value={answers.contactNumber} onChange={(event) => update("contactNumber", numbersOnly(event.target.value))} disabled={loading} />
              ) : (
                <div className="pre-submission-contact-number">
                  <select
                    aria-label="Country calling code"
                    value={contactCountry}
                    onChange={(event) => { setContactCountry(event.target.value); setError(null); }}
                    disabled={loading}
                  >
                    {phoneCountries.map(({ iso, name, code }) => <option key={iso} value={iso}>{name} (+{code})</option>)}
                  </select>
                  <input aria-label="Contact number" type="text" inputMode="numeric" pattern="[0-9]*" value={answers.contactNumber} onChange={(event) => updateContactNumber(event.target.value)} disabled={loading} />
                </div>
              )}
            </Input>
          </div>
        </Field>
      )}
      {step === 4 && (
        <Field legend="Attachments">
          <div className="pre-submission-input">
            <span>Upload the draft document</span>
            <Dropzone
              selectedFile={selectedFile}
              detail="PDF, DOCX, ODT · Maximum 25 MB · Required"
              disabled={loading}
              onFileSelect={selectDraft}
              onRemove={() => selectDraft(null)}
            />
            {fieldError("attachment") && <span className="field-error" role="alert">{fieldError("attachment")}</span>}
          </div>
          <Field legend="Urgency level" nested>
            <OptionGroup name="urgencyLevel" value={answers.urgencyLevel} onChange={update} options={[["standard", "Standard"], ["urgent", "Urgent"]]} disabled={loading} />
          </Field>
        </Field>
      )}
      {error && !error.field && <div className="auth-error" role="alert">{error.message}</div>}
    </div><div className="pre-submission-footer"><button type="button" className="outline" onClick={step === 1 ? close : () => { setStep((current) => current - 1); setError(null); }} disabled={loading}>{step === 1 ? "Cancel" : <><ArrowLeft size={16} /> Back</>}</button><button type="button" className="primary" onClick={next} disabled={loading}>{loading ? "Loading..." : step === 4 ? "Continue to Confirmation" : "Next"}<ArrowRight size={16} /></button></div>
  </div></div>;
}
function Field({ legend, nested = false, children }) { return <fieldset className={`pre-submission-field${nested ? " pre-submission-field--nested" : ""}`}><legend>{legend}</legend>{children}</fieldset>; }
function Input({ label, error, wide = false, children }) {
  return (
    <label className={`pre-submission-input${wide ? " pre-submission-input--wide" : ""}`}>
      {label}
      {children}
      {error && <span className="field-error" role="alert">{error}</span>}
    </label>
  );
}
function Label({ text, type = "text", value, onChange, disabled, error }) {
  return <Input label={text} error={error}><input type={type} value={value} onChange={(event) => onChange(event.target.value)} disabled={disabled} /></Input>;
}
function OptionGroup({ name, value, onChange, options, disabled }) { return <div className={`radio-group radio-group--${options.length}`}>{options.map(([optionValue, label, detail]) => <label className={value === optionValue ? "selected" : ""} key={optionValue}><input type="radio" name={name} value={optionValue} checked={value === optionValue} onChange={(event) => onChange(name, event.target.value)} disabled={disabled} /><span><b>{label}</b>{detail && <small>{detail}</small>}</span></label>)}</div>; }
function isValidEmail(value) { return /^\S+@\S+\.\S+$/.test(value.trim()); }
function numbersOnly(value) { return value.replace(/\D/g, "").slice(0, 15); }

function draftFileError(file) {
  if (!file) return "Please select a document before continuing to confirmation.";
  if (!/\.(pdf|docx|odt)$/i.test(file.name) || file.size > 25 * 1024 * 1024) {
    return "Choose a PDF, DOCX, or ODT document up to 25 MB.";
  }
  return "";
}
