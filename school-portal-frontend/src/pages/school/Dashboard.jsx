import { useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import api from "../../services/api";
import { getStoredFeatures } from "../../utils/authStorage";
import { BRANDING_IMAGE_GUIDE, compressBrandingImage } from "../../utils/profileImage";
import "./Dashboard.css";

import heroArt from "../../assets/dashboard/features.svg";
import cbtArt from "../../assets/dashboard/staff.svg";
import resultsArt from "../../assets/dashboard/hero.svg";
import classArt from "../../assets/dashboard/modules.svg";
import brandingArt from "../../assets/dashboard/branding.svg";
import SchoolSubscriptionStatus from "./SchoolSubscriptionStatus";
import "../../components/FeatureShell.css";

const formatCount = (value) => {
  const n = Number(value || 0);
  return Number.isFinite(n) ? n.toLocaleString() : "0";
};

const MetricIcon = ({ kind }) => {
  const paths = {
    students: "M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8c0-3.3 3.1-6 7-6s7 2.7 7 6",
    fees: "M7 3h10v18H7zM9 7h6M9 11h6M12 15h.01",
    gender: "M12 3v12m0-12 3 3m-3-3-3 3m0 12h6",
    staff: "M4 20v-2a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z",
  };

  return (
    <span className="sd-metric-icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
        <path d={paths[kind] || paths.students} />
      </svg>
    </span>
  );
};
const formatSessionStatus = (status) => {
  const value = String(status || "").toLowerCase();
  if (value === "current") return "Current";
  if (value === "completed") return "Completed";
  return "Pending";
};

const defaultBehaviourCriteria = () => Array.from({ length: 10 }, (_, index) => ({
  key: `criterion_${index + 1}`,
  label: "",
}));

const defaultCommentOnlyCriteria = (count = 10) => Array.from({ length: count }, (_, index) => ({
  key: `learning_area_${index + 1}`,
  label: `Learning Area ${index + 1}`,
}));

const DEFAULT_GRADING_ROWS = [
  { from: 0, to: 29, grade: "F", remark: "FAIL" },
  { from: 30, to: 39, grade: "E", remark: "NEEDS IMPROVEMENT" },
  { from: 40, to: 49, grade: "D", remark: "DEVELOPING" },
  { from: 50, to: 59, grade: "C", remark: "SATISFACTORY" },
  { from: 60, to: 69, grade: "B", remark: "GOOD" },
  { from: 70, to: 79, grade: "B+", remark: "VERY GOOD" },
  { from: 80, to: 89, grade: "A", remark: "EXCELLENT" },
  { from: 90, to: 100, grade: "A+", remark: "OUTSTANDING" },
];

const normalizeGradingRows = (rawRows) => {
  const source = Array.isArray(rawRows) && rawRows.length ? rawRows : DEFAULT_GRADING_ROWS;
  let nextFrom = 0;
  let canContinue = true;
  const rows = source.slice(0, 10).map((row) => {
    const toValue = row?.to === "" || row?.to === null || row?.to === undefined ? "" : Math.max(0, Math.min(100, Number(row.to)));
    const grade = String(row?.grade || "").trim();
    const remark = String(row?.remark || "").trim();
    const isBlank = toValue === "" && grade === "" && remark === "";
    const from = !isBlank && canContinue ? nextFrom : "";
    if (toValue === "" || Number(toValue) < Number(nextFrom)) {
      canContinue = false;
    } else if (!isBlank) {
      nextFrom = Number(toValue) + 1;
    }
    return { from, to: toValue, grade, remark };
  });
  while (rows.length < 10) rows.push({ from: "", to: "", grade: "", remark: "" });
  return rows;
};

function SettingsAccordion({ title, description, className = "", open, onToggle, children }) {
  return (
    <section className={`sd-card school-settings__section ${className}`}>
      <button type="button" className="school-settings__toggle" onClick={onToggle} aria-expanded={open}>
        <span>
          <strong>{title}</strong>
          <small>{description}</small>
        </span>
        <span className={`school-settings__chevron${open ? " school-settings__chevron--open" : ""}`} aria-hidden="true">⌄</span>
      </button>
      {open ? <div className="school-settings__body">{children}</div> : null}
    </section>
  );
}

function SchoolDashboard({ settingsOnly = false }) {
  const navigate = useNavigate();
  const [stats, setStats] = useState({
    school_name: "",
    school_location: "",
    contact_email: "",
    contact_phone: "",
    show_result_position: true,
    paystack_subaccount_code: "",
    results_published: false,
    school_results_published: false,
    results_effectively_published: false,
    school_logo_url: "",
    head_of_school_name: "",
    head_signature_url: "",
    students: 0,
    male_students: 0,
    female_students: 0,
    unspecified_students: 0,
    profile_completeness_notices: [],
    staff: 0,
    enabled_modules: 0,
    behaviour_schema: { criteria: defaultBehaviourCriteria() },
    comment_only_schema: { criteria: defaultCommentOnlyCriteria() },
    grading_schema: DEFAULT_GRADING_ROWS,
  });
  const [loading, setLoading] = useState(true);
  const [headOfSchoolName, setHeadOfSchoolName] = useState("");
  const [schoolLocation, setSchoolLocation] = useState("");
  const [contactEmail, setContactEmail] = useState("");
  const [contactPhone, setContactPhone] = useState("");
  const [schoolMotto, setSchoolMotto] = useState("");
  const [showResultPosition, setShowResultPosition] = useState(true);
  const [paystackSubaccountCode, setPaystackSubaccountCode] = useState("");
  const [logoFile, setLogoFile] = useState(null);
  const [signatureFile, setSignatureFile] = useState(null);
  const [processingBrandingImage, setProcessingBrandingImage] = useState(false);
  const [savingBranding, setSavingBranding] = useState(false);
  const [resultPublication, setResultPublication] = useState("unpublish");
  const [savingResultPublication, setSavingResultPublication] = useState(false);
  const [showResultPublicationConfirmation, setShowResultPublicationConfirmation] = useState(false);
  const [resultPublicationCode, setResultPublicationCode] = useState("");
  const logoInputRef = useRef(null);
  const signatureInputRef = useRef(null);
  const [enabledFeatures, setEnabledFeatures] = useState(() => getStoredFeatures());
  const [sessions, setSessions] = useState([]);
  const [updatingSessionId, setUpdatingSessionId] = useState(null);
  const [behaviourCriteria, setBehaviourCriteria] = useState(defaultBehaviourCriteria);
  const [savingBehaviourCriteria, setSavingBehaviourCriteria] = useState(false);
  const [gradingRows, setGradingRows] = useState(() => normalizeGradingRows(DEFAULT_GRADING_ROWS));
  const [savingGradingRules, setSavingGradingRules] = useState(false);
  const [commentOnlyCriteria, setCommentOnlyCriteria] = useState(defaultCommentOnlyCriteria);
  const [commentOnlyAreaCount, setCommentOnlyAreaCount] = useState(10);
  const [savingCommentOnlyCriteria, setSavingCommentOnlyCriteria] = useState(false);
  const [openSettings, setOpenSettings] = useState({
    information: true,
    behaviour: false,
    grading: false,
    commentsOnly: false,
    results: false,
    sessions: false,
  });

  useEffect(() => {
    const load = async () => {
      setLoading(true);
      try {
        const [res, featuresRes, sessionsRes] = await Promise.all([
          api.get("/api/school-admin/stats"),
          api.get("/api/schools/features").catch(() => null),
          api.get("/api/school-admin/academic-sessions").catch(() => null),
        ]);
        setStats({
          school_name: res.data?.school_name ?? "",
          school_location: res.data?.school_location ?? "",
          contact_email: res.data?.contact_email ?? "",
          contact_phone: res.data?.contact_phone ?? "",
          school_motto: res.data?.school_motto ?? "",
          show_result_position: Boolean(res.data?.show_result_position ?? true),
          paystack_subaccount_code: res.data?.paystack_subaccount_code ?? "",
          results_published: Boolean(res.data?.results_published),
          school_results_published: Boolean(res.data?.school_results_published),
          results_effectively_published: Boolean(res.data?.results_effectively_published),
          school_logo_url: res.data?.school_logo_url ?? "",
          head_of_school_name: res.data?.head_of_school_name ?? "",
          head_signature_url: res.data?.head_signature_url ?? "",
          students: res.data?.students ?? 0,
          active_students: res.data?.active_students ?? 0,
          fees_unpaid_students: res.data?.fees_unpaid_students ?? 0,
          male_students: res.data?.male_students ?? 0,
          female_students: res.data?.female_students ?? 0,
          unspecified_students: res.data?.unspecified_students ?? 0,
          profile_completeness_notices: Array.isArray(res.data?.profile_completeness_notices)
            ? res.data.profile_completeness_notices
            : [],
          staff: res.data?.staff ?? 0,
          enabled_modules: res.data?.enabled_modules ?? 0,
          behaviour_schema: res.data?.behaviour_schema ?? { criteria: defaultBehaviourCriteria() },
          comment_only_schema: res.data?.comment_only_schema ?? { criteria: defaultCommentOnlyCriteria() },
          grading_schema: res.data?.grading_schema ?? DEFAULT_GRADING_ROWS,
        });
        setBehaviourCriteria(Array.isArray(res.data?.behaviour_schema?.criteria) ? res.data.behaviour_schema.criteria : defaultBehaviourCriteria());
        const savedCommentOnlyCriteria = Array.isArray(res.data?.comment_only_schema?.criteria) && res.data.comment_only_schema.criteria.length
          ? res.data.comment_only_schema.criteria
          : defaultCommentOnlyCriteria();
        setCommentOnlyCriteria(savedCommentOnlyCriteria);
        setCommentOnlyAreaCount(Math.max(1, Math.min(15, savedCommentOnlyCriteria.length)));
        setGradingRows(normalizeGradingRows(res.data?.grading_schema));
        setHeadOfSchoolName(res.data?.head_of_school_name ?? "");
        setSchoolLocation(res.data?.school_location ?? "");
        setContactEmail(res.data?.contact_email ?? "");
        setContactPhone(res.data?.contact_phone ?? "");
        setSchoolMotto(res.data?.school_motto ?? "");
        setShowResultPosition(Boolean(res.data?.show_result_position ?? true));
        setPaystackSubaccountCode(res.data?.paystack_subaccount_code ?? "");
        setResultPublication(res.data?.school_results_published ? "publish" : "unpublish");

        setEnabledFeatures(Array.isArray(featuresRes?.data?.data) ? featuresRes.data.data : []);
        setSessions(Array.isArray(sessionsRes?.data?.data) ? sessionsRes.data.data : []);
      } catch {
        setStats({
          school_name: "",
          school_location: "",
          contact_email: "",
          contact_phone: "",
          school_motto: "",
          show_result_position: true,
          paystack_subaccount_code: "",
          results_published: false,
          school_results_published: false,
          results_effectively_published: false,
          school_logo_url: "",
          head_of_school_name: "",
          head_signature_url: "",
          students: 0,
          active_students: 0,
          fees_unpaid_students: 0,
          male_students: 0,
          female_students: 0,
          unspecified_students: 0,
          staff: 0,
          enabled_modules: 0,
          behaviour_schema: { criteria: defaultBehaviourCriteria() },
          comment_only_schema: { criteria: defaultCommentOnlyCriteria() },
          grading_schema: DEFAULT_GRADING_ROWS,
        });
        setHeadOfSchoolName("");
        setSchoolLocation("");
        setContactEmail("");
        setContactPhone("");
        setSchoolMotto("");
        setShowResultPosition(true);
        setPaystackSubaccountCode("");
        setResultPublication("unpublish");
        setEnabledFeatures([]);
        setSessions([]);
      } finally {
        setLoading(false);
      }
    };

    load();
  }, []);

  const pickBrandingFile = async (event, kind) => {
    const file = event.target.files?.[0] || null;
    event.target.value = "";
    if (!file) return;

    if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
      alert("Image must be JPG, PNG, or WEBP.");
      return;
    }

    setProcessingBrandingImage(true);
    try {
      const compressed = await compressBrandingImage(
        file,
        kind === "signature"
          ? { maxWidth: 1200, maxHeight: 400, maxBytes: 150 * 1024 }
          : { maxWidth: 1200, maxHeight: 1200, maxBytes: BRANDING_IMAGE_GUIDE.maxBytes }
      );
      if (kind === "logo") setLogoFile(compressed);
      else setSignatureFile(compressed);
    } catch (error) {
      alert(error?.message || "Failed to process image.");
    } finally {
      setProcessingBrandingImage(false);
    }
  };
  const saveBranding = async () => {
    const normalizedHeadName = (headOfSchoolName || "").trim();
    const normalizedLocation = (schoolLocation || "").trim();
    const normalizedContactEmail = (contactEmail || "").trim();
    const normalizedContactPhone = (contactPhone || "").trim();
    const normalizedSchoolMotto = (schoolMotto || "").trim();
    const normalizedSubaccountCode = (paystackSubaccountCode || "").trim();
    const existingHeadName = (stats.head_of_school_name || "").trim();
    const existingLocation = (stats.school_location || "").trim();
    const existingContactEmail = (stats.contact_email || "").trim();
    const existingContactPhone = (stats.contact_phone || "").trim();
    const existingSchoolMotto = (stats.school_motto || "").trim();
    const existingShowResultPosition = Boolean(stats.show_result_position ?? true);
    const existingSubaccountCode = (stats.paystack_subaccount_code || "").trim();
    const hasHeadNameChange = normalizedHeadName !== existingHeadName;
    const hasLogoChange = Boolean(logoFile);
    const hasSignatureChange = Boolean(signatureFile);
    const hasLocationChange = normalizedLocation !== existingLocation;
    const hasContactEmailChange = normalizedContactEmail !== existingContactEmail;
    const hasContactPhoneChange = normalizedContactPhone !== existingContactPhone;
    const hasSchoolMottoChange = normalizedSchoolMotto !== existingSchoolMotto;
    const hasShowResultPositionChange = Boolean(showResultPosition) !== existingShowResultPosition;
    const hasSubaccountCodeChange = normalizedSubaccountCode !== existingSubaccountCode;

    if (!hasHeadNameChange && !hasLogoChange && !hasSignatureChange && !hasLocationChange && !hasContactEmailChange && !hasContactPhoneChange && !hasSchoolMottoChange && !hasShowResultPositionChange && !hasSubaccountCodeChange) {
      return alert("No school information changes to save.");
    }

    setSavingBranding(true);
    try {
      const fd = new FormData();
      fd.append("head_of_school_name", normalizedHeadName);
      fd.append("school_location", normalizedLocation);
      fd.append("contact_email", normalizedContactEmail);
      fd.append("contact_phone", normalizedContactPhone);
      fd.append("school_motto", normalizedSchoolMotto);
      fd.append("show_result_position", showResultPosition ? "1" : "0");
      fd.append("paystack_subaccount_code", normalizedSubaccountCode);
      if (logoFile) fd.append("logo", logoFile);
      if (signatureFile) fd.append("head_signature", signatureFile);

      const res = await api.post("/api/school-admin/branding", fd, {
        headers: { "Content-Type": "multipart/form-data" },
      });

      const data = res.data?.data || {};
      setStats((prev) => ({
        ...prev,
        school_name: data.school_name ?? prev.school_name,
        head_of_school_name: data.head_of_school_name ?? prev.head_of_school_name,
        school_logo_url: data.school_logo_url ?? prev.school_logo_url,
        head_signature_url: data.head_signature_url ?? prev.head_signature_url,
        school_location: data.school_location ?? prev.school_location,
        contact_email: Object.prototype.hasOwnProperty.call(data, "contact_email")
          ? (data.contact_email ?? "")
          : prev.contact_email,
          contact_phone: Object.prototype.hasOwnProperty.call(data, "contact_phone")
            ? (data.contact_phone ?? "")
            : prev.contact_phone,
          school_motto: Object.prototype.hasOwnProperty.call(data, "school_motto")
            ? (data.school_motto ?? "")
            : prev.school_motto,
          show_result_position: Object.prototype.hasOwnProperty.call(data, "show_result_position")
            ? Boolean(data.show_result_position)
            : prev.show_result_position,
          paystack_subaccount_code: Object.prototype.hasOwnProperty.call(data, "paystack_subaccount_code")
            ? (data.paystack_subaccount_code ?? "")
            : prev.paystack_subaccount_code,
      }));
      setHeadOfSchoolName(data.head_of_school_name ?? normalizedHeadName);
      setLogoFile(null);
      setSignatureFile(null);
      setSchoolLocation(data.school_location ?? normalizedLocation);
      setContactEmail(
        Object.prototype.hasOwnProperty.call(data, "contact_email")
          ? (data.contact_email ?? "")
          : normalizedContactEmail
      );
      setContactPhone(
        Object.prototype.hasOwnProperty.call(data, "contact_phone")
          ? (data.contact_phone ?? "")
          : normalizedContactPhone
      );
      setSchoolMotto(
        Object.prototype.hasOwnProperty.call(data, "school_motto")
          ? (data.school_motto ?? "")
          : normalizedSchoolMotto
      );
      setShowResultPosition(
        Object.prototype.hasOwnProperty.call(data, "show_result_position")
          ? Boolean(data.show_result_position)
          : Boolean(showResultPosition)
      );
      setPaystackSubaccountCode(
        Object.prototype.hasOwnProperty.call(data, "paystack_subaccount_code")
          ? (data.paystack_subaccount_code ?? "")
          : normalizedSubaccountCode
      );
      alert("School information updated");
    } catch (err) {
      const apiMessage = err?.response?.data?.message;
      const firstValidationError = Object.values(err?.response?.data?.errors || {})
        .flat()
        .find(Boolean);
      alert(firstValidationError || apiMessage || "Failed to update contact information");
    } finally {
      setSavingBranding(false);
    }
  };

  const saveBehaviourCriteria = async () => {
    const criteria = behaviourCriteria.map((criterion, index) => ({
      key: `criterion_${index + 1}`,
      label: String(criterion.label || "").trim(),
    }));
    if (criteria.some((criterion) => !criterion.label)) {
      return alert("Name all 10 general behaviour criteria before saving.");
    }

    setSavingBehaviourCriteria(true);
    try {
      const res = await api.put("/api/school-admin/general-behaviour", { criteria });
      const schema = res.data?.data ?? { criteria };
      setBehaviourCriteria(Array.isArray(schema.criteria) ? schema.criteria : criteria);
      setStats((prev) => ({ ...prev, behaviour_schema: schema }));
      alert(res.data?.message || "General behaviour criteria saved.");
    } catch (err) {
      const firstValidationError = Object.values(err?.response?.data?.errors || {}).flat().find(Boolean);
      alert(firstValidationError || err?.response?.data?.message || "Failed to save general behaviour criteria.");
    } finally {
      setSavingBehaviourCriteria(false);
    }
  };

  const updateGradingRow = (index, field, value) => {
    setGradingRows((previous) => {
      const next = previous.map((row, rowIndex) => rowIndex === index ? { ...row, [field]: field === "to" ? value.replace(/[^0-9]/g, "") : value } : { ...row });
      return normalizeGradingRows(next);
    });
  };

  const saveGradingRules = async () => {
    const usedRows = [];
    let expectedFrom = 0;
    for (let index = 0; index < gradingRows.length; index += 1) {
      const row = gradingRows[index];
      const grade = String(row.grade || "").trim();
      const remark = String(row.remark || "").trim();
      const to = row.to === "" ? "" : Number(row.to);
      const blank = grade === "" && remark === "" && to === "";
      if (blank) continue;
      if (!Number.isInteger(to) || to < expectedFrom || to > 100 || grade === "") {
        alert(`Complete grading row ${index + 1} with a valid To score and grade.`);
        return;
      }
      usedRows.push({ from: expectedFrom, to, grade, remark });
      expectedFrom = to + 1;
    }
    if (!usedRows.length || usedRows[usedRows.length - 1].to !== 100) {
      alert("Your grading rules must cover every score from 0 to 100.");
      return;
    }

    setSavingGradingRules(true);
    try {
      const res = await api.put("/api/school-admin/grading-schema", { grading_schema: usedRows });
      const saved = res.data?.data || usedRows;
      setGradingRows(normalizeGradingRows(saved));
      setStats((previous) => ({ ...previous, grading_schema: saved }));
      alert(res.data?.message || "Grading rules saved.");
    } catch (err) {
      const firstValidationError = Object.values(err?.response?.data?.errors || {}).flat().find(Boolean);
      alert(firstValidationError || err?.response?.data?.message || "Failed to save grading rules.");
    } finally {
      setSavingGradingRules(false);
    }
  };

  const updateCommentOnlyAreaCount = (value) => {
    const count = Math.max(1, Math.min(15, Number(value) || 1));
    setCommentOnlyAreaCount(count);
    setCommentOnlyCriteria((previous) => Array.from({ length: count }, (_, index) => (
      previous[index] || { key: `learning_area_${index + 1}`, label: `Learning Area ${index + 1}` }
    )));
  };

  const saveCommentOnlyCriteria = async () => {
    const criteria = commentOnlyCriteria.slice(0, commentOnlyAreaCount).map((criterion, index) => ({
      key: `learning_area_${index + 1}`,
      label: String(criterion.label || "").trim(),
    }));
    if (criteria.some((criterion) => !criterion.label)) {
      alert(`Name all ${commentOnlyAreaCount} comments-only learning areas before saving.`);
      return;
    }

    setSavingCommentOnlyCriteria(true);
    try {
      const res = await api.put("/api/school-admin/comment-only-learning-areas", { criteria });
      const schema = res.data?.data || { criteria };
      setCommentOnlyCriteria(Array.isArray(schema.criteria) ? schema.criteria : criteria);
      setStats((previous) => ({ ...previous, comment_only_schema: schema }));
      alert(res.data?.message || "Comments-only learning areas saved.");
    } catch (err) {
      const firstValidationError = Object.values(err?.response?.data?.errors || {}).flat().find(Boolean);
      alert(firstValidationError || err?.response?.data?.message || "Failed to save comments-only learning areas.");
    } finally {
      setSavingCommentOnlyCriteria(false);
    }
  };
  const cancelResultPublication = () => {
    setResultPublication(stats.school_results_published ? "publish" : "unpublish");
    setResultPublicationCode("");
    setShowResultPublicationConfirmation(false);
  };

  const requestResultPublicationSave = () => {
    const nextPublished = resultPublication === "publish";
    if (nextPublished === Boolean(stats.school_results_published)) {
      return alert("No result publication changes to save.");
    }

    setResultPublicationCode("");
    setShowResultPublicationConfirmation(true);
  };

  const saveResultPublication = async () => {
    if (!/^2026$/.test(resultPublicationCode)) {
      return alert("Enter the publication confirmation code.");
    }

    setSavingResultPublication(true);
    try {
      const res = await api.put("/api/school-admin/results-publication", {
        published: resultPublication === "publish",
        confirmation_code: resultPublicationCode,
      });
      const data = res.data?.data || {};
      setStats((prev) => ({
        ...prev,
        results_published: Boolean(data.results_published),
        school_results_published: Boolean(data.school_results_published),
        results_effectively_published: Boolean(data.results_effectively_published),
      }));
      setResultPublication(data.school_results_published ? "publish" : "unpublish");
      setResultPublicationCode("");
      setShowResultPublicationConfirmation(false);
      alert(res.data?.message || "Result publication updated.");
    } catch (err) {
      const firstValidationError = Object.values(err?.response?.data?.errors || {})
        .flat()
        .find(Boolean);
      alert(firstValidationError || err?.response?.data?.message || "Failed to update result publication.");
    } finally {
      setSavingResultPublication(false);
    }
  };
  const updateSessionStatus = async (session, status) => {
    let payload = { status };

    if (status === "current") {
      const currentSelectionCode = window.prompt("Enter current selection code (4722):");
      if (currentSelectionCode === null) return;
      payload = { status, current_selection_code: currentSelectionCode.trim() };
    }

    setUpdatingSessionId(session.id);
    try {
      const res = await api.patch(`/api/school-admin/academic-sessions/${session.id}/status`, payload);
      const data = res.data || {};
      setSessions(Array.isArray(data.sessions) ? data.sessions : []);
      setStats((previous) => ({
        ...previous,
        results_published: Boolean(data.results_published),
        school_results_published: Boolean(data.school_results_published),
        results_effectively_published: Boolean(data.results_effectively_published),
      }));
      setResultPublication(data.school_results_published ? "publish" : "unpublish");
      alert(data.message || "Academic session status updated successfully.");
    } catch (err) {
      const firstValidationError = Object.values(err?.response?.data?.errors || {})
        .flat()
        .find(Boolean);
      alert(firstValidationError || err?.response?.data?.message || "Failed to update academic session status.");
    } finally {
      setUpdatingSessionId(null);
    }
  };

  const featureCards = [
    {
      key: "cbt",
      title: "CBT",
      description: "Computer-based testing with secure timed exams.",
      art: cbtArt,
    },
    {
      key: "results",
      title: "Exam Results",
      description: "Students rejoicing over exam results and performance growth.",
      art: resultsArt,
    },
    {
      key: "class",
      title: "Learners in Class",
      description: "Learners in class with active participation and engagement.",
      art: classArt,
    },
  ];

  const resultsAvailableToStudents = Boolean(stats.results_effectively_published);
  const resultPublicationStatus = resultsAvailableToStudents
    ? "Results are now available to students."
    : stats.school_results_published
      ? "Results are awaiting approval before they are available to students."
      : "Results are not available to students.";

  const populationStats = [
    { key: "students", icon: "students", label: "Students In Use", value: stats.students, detail: "Active plus fees unpaid", tone: "ocean" },
    { key: "active", icon: "students", label: "Active Students", value: stats.active_students, detail: "Can sign in", tone: "emerald" },
    { key: "fees", icon: "fees", label: "Fees Unpaid", value: stats.fees_unpaid_students, detail: "Included in billing", tone: "amber" },
    { key: "male", icon: "gender", label: "Male Students", value: stats.male_students, detail: "Live student profile count", tone: "violet" },
    { key: "female", icon: "gender", label: "Female Students", value: stats.female_students, detail: "Live student profile count", tone: "rose" },
    { key: "staff", icon: "staff", label: "Active Staff", value: stats.staff, detail: "Current staff access", tone: "indigo" },
  ];
  const websiteEnabled = enabledFeatures.some((item) => String(item?.feature || "").toLowerCase() === "website" && Boolean(item?.enabled));
  const entranceExamEnabled = enabledFeatures.some((item) => String(item?.feature || "").toLowerCase() === "entrance_exam" && Boolean(item?.enabled));

  const informationReady =
    Boolean((schoolLocation || stats.school_location || "").trim()) &&
    Boolean((contactEmail || stats.contact_email || "").trim()) &&
    Boolean((contactPhone || stats.contact_phone || "").trim());

  return (
    <div className={`school-dashboard${settingsOnly ? " school-settings-only" : ""}`}>
      {settingsOnly ? (
        <section className="sd-card sd-hero school-settings__hero">
          <div className="sd-hero__content">
            <p className="sd-kicker">School</p>
            <h1>{stats.school_name || "School Settings"}</h1>
            <p className="sd-subtext">Manage school information, behaviour, grading, result availability, and academic session status in one place.</p>
            <div className="sd-actions school-settings__hero-actions">
              <button type="button" className="academic-inner__back-btn" onClick={() => navigate(-1)}>Back</button>
            </div>
          </div>
          <div className="sd-hero__visual">
            <img src={brandingArt} alt="School settings illustration" />
          </div>
        </section>
      ) : <>
      <section className="sd-card sd-hero">
        <div className="sd-hero__content">
          <p className="sd-kicker">School Admin Dashboard</p>
          <h1>{stats.school_name || "Your School"}</h1>
          <p className="sd-subtext">
            Modern school operations dashboard for academics, staff, and student performance.
          </p>

          <div className="sd-tags">
            <span className="sd-tag">{informationReady ? "Contact Ready" : "Contact Incomplete"}</span>
            <span className="sd-tag sd-tag--soft">{formatCount(stats.enabled_modules)} Enabled Modules</span>
            <SchoolSubscriptionStatus />
          </div>
        </div>

        <div className="sd-hero__visual">
          <img src={heroArt} alt="School features illustration" />
        </div>
      </section>

      <section className="sd-card sd-main-features">
        <div className="sd-section-head">
          <h2>Main Features</h2>
          <p>Three core tools for academic workflow.</p>
        </div>

        <div className="sd-features-grid">
          {featureCards.map((item) => (
            <article key={item.key} className="sd-feature-card">
              <img src={item.art} alt={`${item.title} illustration`} />
              <div>
                <h3>{item.title}</h3>
                <p>{item.description}</p>
              </div>
            </article>
          ))}
        </div>
      </section>

      <section className="sd-card sd-population">
        <div className="sd-section-head">
          <h2>Population Details</h2>
          <p>Live count of active students, fees-unpaid students, student profiles, and active staff.</p>
        </div>

        <div className="sd-population-grid">
          {populationStats.map((item) => {
            const share = stats.students > 0 && item.key !== "staff"
              ? Math.min(100, Math.round((Number(item.value || 0) / Number(stats.students || 1)) * 100))
              : 100;

            return (
              <article key={item.key} className={`sd-population-item sd-population-item--${item.tone}`}>
                <div className="sd-population-item__head">
                  <MetricIcon kind={item.icon} />
                  <p>{item.label}</p>
                </div>
                <h3>{loading ? "..." : formatCount(item.value)}</h3>
                <small>{item.detail}</small>
                <div className="sd-population-meter" aria-label={`${item.label}: ${share}%`}>
                  <span style={{ width: `${share}%` }} />
                </div>
              </article>
            );
          })}
        </div>
        {!loading && (stats.profile_completeness_notices || []).map((notice) => {
          const count = Number(notice?.count || 0);
          if (count <= 0) return null;

          const isSingleProfile = Number(notice?.user_id || 0) > 0;
          const target = isSingleProfile
            ? `/school/admin/users/${notice.role || "student"}/active?user_id=${notice.user_id}`
            : `/school/admin/users/${notice.role || "student"}/active?missing_field=${encodeURIComponent(notice.field || "")}`;

          return (
            <p key={notice.key || notice.field} className="sd-note">
              {formatCount(count)} {notice.role || "user"} record(s) do not have {notice.field || "required profile information"} set yet.{" "}
              <Link to={target}>{isSingleProfile ? "Open profile" : "Review profiles"}</Link>
            </p>
          );
        })}
      </section>
        <section className="sd-card">
          <div className="sd-section-head">
            <h2>Website</h2>
            <p>Manage your public school homepage, About Us content, contact details, school contents, and entrance exam setup.</p>
          </div>
          <div className="sd-actions">
            {websiteEnabled ? <Link to="/school/admin/website" className="sd-link-button">Open Website</Link> : null}
            {websiteEnabled ? <Link to="/school/admin/website?createContent=1" className="sd-link-button">Create Contents</Link> : null}
            {entranceExamEnabled ? <Link to="/school/admin/entrance-exam" className="sd-link-button">Open Entrance Exam</Link> : null}
            <Link to="/school/settings" className="sd-link-button">SCHOOL</Link>
          </div>
        </section>
      </>}
      {settingsOnly ? <>
      <SettingsAccordion
        className="sd-branding"
        title="School Information"
        description="Update school identity, contact details, payment account, and result settings."
        open={openSettings.information}
        onToggle={() => setOpenSettings((current) => ({ ...current, information: !current.information }))}
      >
        <div className="sd-branding__form">
          <div className="sd-section-head">
            <h2>School Information</h2>
            <p>Update the school identity, head details, payment account, and contact information used across your school portal.</p>
          </div>

          <div className="sd-field-grid">
            <div className="sd-field">
              <label>School Logo</label>
              <div className="sd-file-control">
                {logoFile || stats.school_logo_url ? <img src={logoFile ? URL.createObjectURL(logoFile) : stats.school_logo_url} alt="School logo" /> : <span>No logo uploaded</span>}
                <input ref={logoInputRef} type="file" accept="image/png,image/jpeg,image/webp" onChange={(event) => pickBrandingFile(event, "logo")} hidden />
                <button type="button" disabled={processingBrandingImage} onClick={() => logoInputRef.current?.click()}>{processingBrandingImage ? "Processing..." : "Choose Logo"}</button>
              </div>
            </div>

            <div className="sd-field">
              <label>Head of School Name</label>
              <input type="text" value={headOfSchoolName} onChange={(e) => setHeadOfSchoolName(e.target.value)} placeholder="Enter head of school name" />
            </div>

            <div className="sd-field">
              <label>Head Signature or Stamp</label>
              <div className="sd-file-control">
                {signatureFile || stats.head_signature_url ? <img src={signatureFile ? URL.createObjectURL(signatureFile) : stats.head_signature_url} alt="Head signature or stamp" /> : <span>No signature or stamp uploaded</span>}
                <input ref={signatureInputRef} type="file" accept="image/png,image/jpeg,image/webp" onChange={(event) => pickBrandingFile(event, "signature")} hidden />
                <button type="button" disabled={processingBrandingImage} onClick={() => signatureInputRef.current?.click()}>{processingBrandingImage ? "Processing..." : "Choose Signature or Stamp"}</button>
              </div>
            </div>
            <div className="sd-field">
              <label>School Location</label>
              <input
                type="text"
                value={schoolLocation}
                onChange={(e) => setSchoolLocation(e.target.value)}
                placeholder="Enter school address/location"
              />
            </div>

            <div className="sd-field">
              <label>Information Email</label>
              <input
                type="email"
                value={contactEmail}
                onChange={(e) => setContactEmail(e.target.value)}
                placeholder="contact@school.com"
              />
            </div>

            <div className="sd-field">
              <label>Mobile Number</label>
              <input
                type="tel"
                value={contactPhone}
                onChange={(e) => setContactPhone(e.target.value)}
                placeholder="+234 800 000 0000"
              />
            </div>

            <div className="sd-field">
              <label>School Motto</label>
              <input
                type="text"
                value={schoolMotto}
                onChange={(e) => setSchoolMotto(e.target.value)}
                placeholder="Enter school motto"
              />
            </div>

            <div className="sd-field">
              <label>Paystack Subaccount Code</label>
              <input
                type="text"
                value={paystackSubaccountCode}
                onChange={(e) => setPaystackSubaccountCode(e.target.value)}
                placeholder="ACCT_xxxxxxxxx"
              />
            </div>

            <div className="sd-field">
              <label>Result PDF Position</label>
              <label className="sd-checkbox-field">
                <input
                  type="checkbox"
                  checked={showResultPosition}
                  onChange={(e) => setShowResultPosition(e.target.checked)}
                />
                <span>Show position on student result PDF</span>
              </label>
            </div>

          </div>

          <div className="sd-actions">
            <button onClick={saveBranding} disabled={savingBranding || processingBrandingImage}>
              {savingBranding ? "Saving..." : "Save Information"}
            </button>
          </div>
        </div>

        <div className="sd-branding__art">
          <img src={brandingArt} alt="School information artwork" />
        </div>
      </SettingsAccordion>

      <SettingsAccordion
        className="sd-general-behaviour"
        title="General Behaviour"
        description="Set the ten psychomotor and affective criteria used on student results."
        open={openSettings.behaviour}
        onToggle={() => setOpenSettings((current) => ({ ...current, behaviour: !current.behaviour }))}
      >
        <div className="sd-section-head">
          <h2>General Behaviour</h2>
          <p>Name the ten psychomotor and affective criteria class teachers will rate on a 0-5 scale. These labels are unique to your school and appear on student result sheets.</p>
        </div>
        <div className="sd-behaviour-grid">
          {behaviourCriteria.map((criterion, index) => (
            <label key={criterion.key || index} className="sd-field">
              <span>Criterion {index + 1}</span>
              <input
                type="text"
                maxLength={60}
                value={criterion.label || ""}
                onChange={(event) => setBehaviourCriteria((previous) => previous.map((item, itemIndex) => (
                  itemIndex === index ? { ...item, label: event.target.value } : item
                )))}
                placeholder={`Behaviour criterion ${index + 1}`}
              />
            </label>
          ))}
        </div>
        <div className="sd-actions">
          <button onClick={saveBehaviourCriteria} disabled={savingBehaviourCriteria}>
            {savingBehaviourCriteria ? "Saving..." : "Save General Behaviour"}
          </button>
        </div>
      </SettingsAccordion>

      <SettingsAccordion
        className="sd-grading-rules"
        title="Grading Rules"
        description="Set the school-wide score bands for results, previews, transcripts, and PDFs."
        open={openSettings.grading}
        onToggle={() => setOpenSettings((current) => ({ ...current, grading: !current.grading }))}
      >
        <div className="sd-section-head">
          <h2>Grading Rules</h2>
          <p>Set the school-wide score bands used for compact and classic results, previews, transcripts, and PDFs. The bands must run continuously from 0 to 100. A+ is labelled Outstanding by default, and every label can be changed.</p>
        </div>
        <div className="sd-grading-rule-list">
          {gradingRows.map((row, index) => (
            <div className="sd-grading-rule-row" key={`grading-rule-${index}`}>
              <label className="sd-field"><span>From</span><input value={row.from} readOnly placeholder="-" /></label>
              <label className="sd-field"><span>To</span><input type="number" min="0" max="100" value={row.to} onChange={(event) => updateGradingRow(index, "to", event.target.value)} placeholder="-" /></label>
              <label className="sd-field"><span>Grade</span><input maxLength={20} value={row.grade} onChange={(event) => updateGradingRow(index, "grade", event.target.value)} placeholder="A+" /></label>
              <label className="sd-field"><span>Interpretation</span><input maxLength={120} value={row.remark} onChange={(event) => updateGradingRow(index, "remark", event.target.value)} placeholder="OUTSTANDING" /></label>
            </div>
          ))}
        </div>
        <div className="sd-actions">
          <button onClick={saveGradingRules} disabled={savingGradingRules}>{savingGradingRules ? "Saving..." : "Save Grading Rules"}</button>
        </div>
      </SettingsAccordion>

      <SettingsAccordion
        className="sd-comment-only-areas"
        title="Comments-Only Learning Areas"
        description="Set the learning areas for classes that use comments-only results."
        open={openSettings.commentsOnly}
        onToggle={() => setOpenSettings((current) => ({ ...current, commentsOnly: !current.commentsOnly }))}
      >
        <div className="sd-section-head">
          <h2>Comments-Only Learning Areas</h2>
          <p>Choose 1 to 15 learning areas for classes marked Comments-only Result in Super Admin / School Information / Class Templates. Saved assessments keep their own labels, so changing this setup does not rewrite older results.</p>
        </div>
        <label className="sd-field sd-comment-only-count">
          <span>Number of learning areas</span>
          <input type="number" min="1" max="15" value={commentOnlyAreaCount} onChange={(event) => updateCommentOnlyAreaCount(event.target.value)} />
        </label>
        <div className="sd-behaviour-grid sd-comment-only-grid">
          {commentOnlyCriteria.map((criterion, index) => (
            <label key={criterion.key || index} className="sd-field">
              <span>Learning Area {index + 1}</span>
              <input type="text" maxLength={80} value={criterion.label || ""} onChange={(event) => setCommentOnlyCriteria((previous) => previous.map((item, itemIndex) => itemIndex === index ? { ...item, label: event.target.value } : item))} placeholder={`Learning area ${index + 1}`} />
            </label>
          ))}
        </div>
        <div className="sd-actions">
          <button onClick={saveCommentOnlyCriteria} disabled={savingCommentOnlyCriteria}>{savingCommentOnlyCriteria ? "Saving..." : "Save Comments-Only Learning Areas"}</button>
        </div>
      </SettingsAccordion>
      <SettingsAccordion
        className="sd-result-publication"
        title="RESULT"
        description="Control whether the current term result is available to students."
        open={openSettings.results}
        onToggle={() => setOpenSettings((current) => ({ ...current, results: !current.results }))}
      >
        <div className="sd-section-head">
          <h2>RESULT</h2>
          <p>Choose when the current term result should be available to students.</p>
        </div>

        <div className="sd-result-publication__controls">
          <label className="sd-field" htmlFor="result-publication">
            <span>RESULT</span>
            <select
              id="result-publication"
              value={resultPublication}
              onChange={(event) => setResultPublication(event.target.value)}
              disabled={savingResultPublication}
            >
              <option value="publish">PUBLISH</option>
              <option value="unpublish">UNPUBLISH</option>
            </select>
          </label>
          <p className={`sd-result-publication__status${resultsAvailableToStudents ? " sd-result-publication__status--open" : ""}`}>
            {resultPublicationStatus}
          </p>
        </div>

        <div className="sd-actions">
          <button type="button" onClick={requestResultPublicationSave} disabled={savingResultPublication}>
            {savingResultPublication ? "Saving..." : "Save"}
          </button>
          <button type="button" className="sd-actions__alt" onClick={cancelResultPublication} disabled={savingResultPublication}>
            Cancel
          </button>
        </div>
      </SettingsAccordion>

      <SettingsAccordion
        className="sd-session-control"
        title="ACADEMIC SESSIONS"
        description="Review and update the status of each academic session."
        open={openSettings.sessions}
        onToggle={() => setOpenSettings((current) => ({ ...current, sessions: !current.sessions }))}
      >
        <div className="sd-section-head">
          <h2>ACADEMIC SESSIONS</h2>
          <p>After creating a session, confirm its status here. Setting a session current requires code 4722.</p>
        </div>
        <div className="sd-session-table-wrap">
          <table className="sd-session-table">
            <thead>
              <tr>
                <th>S/N</th>
                <th>Session</th>
                <th>Academic Year</th>
                <th>Status</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {sessions.map((session, index) => (
                <tr key={session.id}>
                  <td>{index + 1}</td>
                  <td>{session.session_name || "-"}</td>
                  <td>{session.academic_year || "-"}</td>
                  <td><span className={`sd-session-status sd-session-status--${session.status || "pending"}`}>{formatSessionStatus(session.status)}</span></td>
                  <td>
                    {session.status === "pending" && (
                      <button type="button" onClick={() => updateSessionStatus(session, "current")} disabled={updatingSessionId === session.id}>
                        {updatingSessionId === session.id ? "Updating..." : "Set Current"}
                      </button>
                    )}
                    {session.status === "current" && (
                      <button type="button" className="sd-actions__alt" onClick={() => updateSessionStatus(session, "completed")} disabled={updatingSessionId === session.id}>
                        {updatingSessionId === session.id ? "Updating..." : "Set Completed"}
                      </button>
                    )}
                    {session.status === "completed" && (
                      <button type="button" onClick={() => updateSessionStatus(session, "current")} disabled={updatingSessionId === session.id}>
                        {updatingSessionId === session.id ? "Updating..." : "Set Current"}
                      </button>
                    )}
                  </td>
                </tr>
              ))}
              {sessions.length === 0 && (
                <tr><td colSpan="5">No academic sessions yet. Create one from Academic Session first.</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </SettingsAccordion>
      </> : null}

      {showResultPublicationConfirmation ? (
        <div className="sd-modal-backdrop" role="presentation">
          <div className="sd-modal-card" role="dialog" aria-modal="true" aria-labelledby="result-publication-title">
            <div className="sd-modal-head">
              <h3 id="result-publication-title">Confirm Result Publication</h3>
              <button type="button" className="sd-modal-close" onClick={cancelResultPublication} disabled={savingResultPublication}>Close</button>
            </div>
            <p className="sd-modal-help">
              Enter the school administration confirmation code to {resultPublication === "publish" ? "publish" : "unpublish"} the current term result.
            </p>
            <label className="sd-field">
              <span>Confirmation Code</span>
              <input
                type="password"
                inputMode="numeric"
                autoComplete="one-time-code"
                maxLength={4}
                value={resultPublicationCode}
                onChange={(event) => setResultPublicationCode(event.target.value.replace(/\D/g, "").slice(0, 4))}
                placeholder="Enter code"
                disabled={savingResultPublication}
              />
            </label>
            <div className="sd-actions">
              <button type="button" onClick={saveResultPublication} disabled={savingResultPublication}>
                {savingResultPublication ? "Saving..." : "Confirm Save"}
              </button>
              <button type="button" className="sd-actions__alt" onClick={cancelResultPublication} disabled={savingResultPublication}>Cancel</button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  );
}

export default SchoolDashboard;
