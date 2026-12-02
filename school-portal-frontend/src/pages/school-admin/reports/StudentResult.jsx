import { useEffect, useMemo, useState } from "react";
import api from "../../../services/api";
import examPrepArt from "../../../assets/results/exam-prep.svg";
import onlineSurveyArt from "../../../assets/results/online-survey.svg";
import certificateArt from "../../../assets/results/certificate.svg";
import { useGeneratedDocumentJob } from "../../../hooks/useGeneratedDocumentJob";
import "../../shared/ResultsShowcase.css";

const asDash = (value) => (value == null || value === "" ? "-" : value);

const displayBehaviourValue = (trait) => {
  const score = Number(trait?.score);
  if (trait?.format === "letter" && Number.isInteger(score) && score >= 0 && score <= 5) {
    return ["-", "E", "D", "C", "B", "A"][score];
  }

  return asDash(trait?.value);
};

const formatMaybeNumber = (value, digits = 2) => {
  if (value == null || value === "") return "-";
  const num = Number(value);
  if (!Number.isFinite(num)) return "-";
  return num.toFixed(digits);
};

const classicComponentCells = (row) => Array.from(
  { length: 5 },
  (_, index) => asDash(row?.classic_components?.psychomotor?.[index])
);


const isThirdTermName = (name = "") => {
  const value = String(name).toLowerCase();
  return value.includes("third") || /(^|\D)3(rd)?(\D|$)/.test(value);
};

const shouldShowThirdTermPreviousTotals = (entry) =>
  entry?.result_type !== "cumulative" &&
  entry?.result_template?.layout !== "classic" &&
  Boolean(
    entry?.result_template?.show_third_term_previous_totals ||
      (entry?.rows || []).some((row) =>
        Object.prototype.hasOwnProperty.call(row || {}, "first_term_total") ||
        Object.prototype.hasOwnProperty.call(row || {}, "second_term_total") ||
        Object.prototype.hasOwnProperty.call(row || {}, "third_term_total")
      )
  );

const activeCaIndicesForEntry = (entry) => {
  const caMaxes = Array.isArray(entry?.assessment_schema?.ca_maxes)
    ? entry.assessment_schema.ca_maxes
    : [30, 0, 0, 0, 0];
  const indices = caMaxes
    .map((max, idx) => (Number(max) > 0 ? idx : null))
    .filter((idx) => idx !== null);
  return indices.length ? indices : [0];
};

export default function StudentResult() {
  const [sessions, setSessions] = useState([]);
  const [studentSearch, setStudentSearch] = useState("");
  const [sessionId, setSessionId] = useState("");
  const [termId, setTermId] = useState("");
  const [entry, setEntry] = useState(null);
  const [context, setContext] = useState(null);
  const [loadingOptions, setLoadingOptions] = useState(true);
  const [searching, setSearching] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [resultType, setResultType] = useState("term");
  const { job, setJob, requesting, setRequesting, downloading, isProcessing, downloadGeneratedFile } = useGeneratedDocumentJob();

  const selectedSession = useMemo(() => {
    if (sessions.length === 0) return null;
    return sessions.find((item) => String(item.id) === String(sessionId)) || sessions[0];
  }, [sessions, sessionId]);

  const selectedTerm = useMemo(() => {
    const terms = selectedSession?.terms || [];
    if (terms.length === 0) return null;
    return terms.find((item) => String(item.id) === String(termId)) || terms.find((item) => item.is_current) || terms[0];
  }, [selectedSession, termId]);

  const canDownload = studentSearch.trim().length > 0 && selectedSession && selectedTerm;
  const supportsCumulative = Boolean(selectedTerm && isThirdTermName(selectedTerm.name));
  const isCumulative = supportsCumulative && resultType === "cumulative";
  const showThirdTermPreviousTotals = shouldShowThirdTermPreviousTotals(entry);
  const entryCaIndices = activeCaIndicesForEntry(entry);
  const entryCommentsOnly = Boolean(entry?.assessment_schema?.comments_only) || entry?.result_template?.layout === "comments_only";
  const usesClassicPreview = !entryCommentsOnly && entry?.result_type !== "cumulative" && entry?.result_template?.layout === "classic";

  const resetPdfState = () => {
    setJob(null);
    setError("");
    setMessage("");
  };

  const loadOptions = async () => {
    setLoadingOptions(true);
    setError("");
    try {
      const res = await api.get("/api/school-admin/reports/student-result/options");
      const payload = res.data?.data || {};
      const loadedSessions = payload.sessions || [];
      setSessions(loadedSessions);

      if (loadedSessions.length === 0) {
        setSessionId("");
        setTermId("");
        return;
      }

      const preferredSessionId = payload.selected_session_id || loadedSessions[0].id;
      const preferredSession = loadedSessions.find((item) => item.id === preferredSessionId) || loadedSessions[0];
      setSessionId(String(preferredSession.id));
      const preferredTerm = (preferredSession.terms || []).find((item) => item.is_current) || (preferredSession.terms || [])[0];
      setTermId(preferredTerm ? String(preferredTerm.id) : "");
    } catch (e) {
      setError(e?.response?.data?.message || "Failed to load student result filters.");
      setSessions([]);
      setSessionId("");
      setTermId("");
    } finally {
      setLoadingOptions(false);
    }
  };

  useEffect(() => {
    loadOptions();
  }, []);

  useEffect(() => {
    if (!selectedSession) {
      setTermId("");
      return;
    }

    const terms = selectedSession.terms || [];
    if (terms.length === 0) {
      setTermId("");
      return;
    }

    const hasCurrent = terms.some((item) => String(item.id) === String(termId));
    if (!hasCurrent) {
      const preferred = terms.find((item) => item.is_current) || terms[0];
      setTermId(String(preferred.id));
    }
  }, [selectedSession, termId]);

  useEffect(() => {
    if (!supportsCumulative && resultType !== "term") {
      setResultType("term");
    }
  }, [supportsCumulative, resultType]);

  const requestParams = () => {
    const params = { student: studentSearch.trim() };
    if (selectedSession?.id) params.academic_session_id = selectedSession.id;
    if (selectedTerm?.id) params.term_id = selectedTerm.id;
    params.result_type = isCumulative ? "cumulative" : "term";
    return params;
  };

  const searchResult = async () => {
    if (!canDownload) return;
    setSearching(true);
    setError("");
    setMessage("");
    try {
      const res = await api.get("/api/school-admin/reports/student-result", {
        params: requestParams(),
      });
      const data = res.data?.data || [];
      setEntry(data[0] || null);
      setContext(res.data?.context || null);
      setMessage(res.data?.message || (data.length === 0 ? "No result record found." : ""));
    } catch (e) {
      setEntry(null);
      setContext(null);
      setMessage("");
      setError(e?.response?.data?.message || "Failed to load student result.");
    } finally {
      setSearching(false);
    }
  };

  const startPdfGeneration = async () => {
    if (!canDownload) return;

    setRequesting(true);
    setError("");
    try {
      const res = await api.post("/api/school-admin/reports/student-result/download-jobs", requestParams());
      setJob(res.data?.data || null);
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || "Failed to start student result PDF generation.");
    } finally {
      setRequesting(false);
    }
  };

  const downloadGeneratedResult = async () => {
    if (!canDownload) return;

    setError("");
    try {
      await downloadGeneratedFile("student_result.pdf");
    } catch (e) {
      setError(e?.message || "Failed to download student result PDF.");
    }
  };

  const handlePdfAction = async () => {
    if (isProcessing || requesting) {
      return;
    }

    if (job?.status === "completed") {
      await downloadGeneratedResult();
      return;
    }

    await startPdfGeneration();
  };

  const pdfActionLabel = (() => {
    if (requesting) return "Starting...";
    if (downloading) return "Downloading...";
    if (job?.status === "completed") return "Download Result PDF";
    if (job?.status === "failed") return "Retry Result PDF";
    if (job?.status === "processing") return "Processing Result...";
    if (job?.status === "pending") return "Queued...";
    return "Generate Result PDF";
  })();

  return (
    <div className="rs-page rs-page--staff">
      <section className="rs-hero">
        <div>
          <span className="rs-pill">School Admin Results Desk</span>
          <h2 className="rs-title">Search a student once, then review or download the result cleanly.</h2>
          <p className="rs-subtitle">
            Use the same polished results workspace style already familiar on the student and staff sides.
          </p>
          <div className="rs-meta">
            <span>{loadingOptions ? "Loading filters..." : `${sessions.length} session${sessions.length === 1 ? "" : "s"}`}</span>
            <span>{selectedTerm?.name || "Select a term"}</span>
          </div>
        </div>

        <div className="rs-hero-art" aria-hidden="true">
          <div className="rs-art rs-art--main">
            <img src={examPrepArt} alt="" />
          </div>
          <div className="rs-art rs-art--survey">
            <img src={onlineSurveyArt} alt="" />
          </div>
          <div className="rs-art rs-art--cert">
            <img src={certificateArt} alt="" />
          </div>
        </div>
      </section>

      <section className="rs-panel">
        <div className="rs-cards" style={{ marginBottom: 14 }}>
          <div className="rs-card-btn" style={{ cursor: "default" }}>
            <h3 className="rs-card-title">Student Email or Name</h3>
            <input
              type="text"
              placeholder="student@example.com or full name"
              value={studentSearch}
              onChange={(e) => {
                setStudentSearch(e.target.value);
                resetPdfState();
              }}
              style={{ marginTop: 10, width: "100%", padding: 10, borderRadius: 10, border: "1px solid #cbd5e1", boxSizing: "border-box" }}
            />
          </div>

          <div className="rs-card-btn" style={{ cursor: "default" }}>
            <h3 className="rs-card-title">Academic Session</h3>
            <select
              value={sessionId}
              onChange={(e) => {
                const value = e.target.value;
                resetPdfState();
                setResultType("term");
                setSessionId(value);
                const next = sessions.find((item) => String(item.id) === value) || null;
                const preferred = (next?.terms || []).find((item) => item.is_current) || (next?.terms || [])[0];
                setTermId(preferred ? String(preferred.id) : "");
              }}
              disabled={loadingOptions}
              style={{ marginTop: 10, width: "100%", padding: 10, borderRadius: 10, border: "1px solid #cbd5e1", boxSizing: "border-box" }}
            >
              {(sessions || []).map((item) => (
                <option key={item.id} value={item.id}>
                  {item.session_name || item.academic_year}
                  {item.is_current ? " (Current)" : ""}
                </option>
              ))}
            </select>
          </div>

          <div className="rs-card-btn" style={{ cursor: "default" }}>
            <h3 className="rs-card-title">Term</h3>
            <select
              value={String(selectedTerm?.id || "")}
              onChange={(e) => {
                setTermId(e.target.value);
                setResultType("term");
                resetPdfState();
              }}
              disabled={loadingOptions}
              style={{ marginTop: 10, width: "100%", padding: 10, borderRadius: 10, border: "1px solid #cbd5e1", boxSizing: "border-box" }}
            >
              {(selectedSession?.terms || []).map((item) => (
                <option key={item.id} value={item.id}>
                  {item.name}
                  {item.is_current ? " (Current)" : ""}
                </option>
              ))}
            </select>
          </div>
        </div>

        <div className="rs-results-head" style={{ marginTop: 0 }}>
          <h3 className="rs-results-title">Student Result Search</h3>
          <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
            <button className="rs-btn" onClick={searchResult} disabled={!canDownload || searching || loadingOptions}>
              {searching ? "Searching..." : "Search"}
            </button>
            <button className="rs-btn" onClick={handlePdfAction} disabled={!canDownload || loadingOptions || requesting || downloading || isProcessing}>
              {pdfActionLabel}
            </button>
          </div>
        </div>

        {supportsCumulative ? (
          <div className="rs-meta" style={{ marginTop: 10 }}>
            <button
              type="button"
              className="rs-btn"
              style={{ opacity: resultType === "term" ? 1 : 0.72 }}
              onClick={() => {
                setResultType("term");
                resetPdfState();
              }}
            >
              Term Result
            </button>
            <button
              type="button"
              className="rs-btn"
              style={{ opacity: resultType === "cumulative" ? 1 : 0.72 }}
              onClick={() => {
                setResultType("cumulative");
                resetPdfState();
              }}
            >
              Cumulative Result
            </button>
          </div>
        ) : null}

        {loadingOptions ? <p className="rs-state rs-state--loading" style={{ marginTop: 10 }}>Loading filters...</p> : null}
        {job?.status === "failed" ? <p className="rs-state rs-state--error" style={{ marginTop: 10 }}>{job.error_message || "Student result PDF generation failed."}</p> : null}
        {error ? <p className="rs-state rs-state--error" style={{ marginTop: 10 }}>{error}</p> : null}
        {message ? <p className="rs-state rs-state--empty" style={{ marginTop: 10 }}>{message}</p> : null}

        {context?.student ? (
          <div className="rs-cards" style={{ marginTop: 16 }}>
            <div className="rs-card-btn" style={{ cursor: "default" }}>
              <h3 className="rs-card-title">Student</h3>
              <p className="rs-card-meta">{context.student.name} ({context.student.email})</p>
            </div>
            <div className="rs-card-btn" style={{ cursor: "default" }}>
              <h3 className="rs-card-title">Session</h3>
              <p className="rs-card-meta">{context.selected_session?.session_name || context.selected_session?.academic_year || "-"}</p>
            </div>
          </div>
        ) : null}

        {entry ? (
          <>
            <div className="rs-results-head">
              <h3 className="rs-results-title">
                {entry.term?.name || "Term Result"}{entry.result_type === "cumulative" ? " Cumulative" : ""}
              </h3>

              <span className="rs-meta" style={{ marginTop: 0 }}>
                <span>{entry.class?.name || "-"}</span>
                {!entryCommentsOnly ? <><span>Average: {formatMaybeNumber(entry.summary?.average_score)}</span><span>Grade: {entry.summary?.overall_grade || "-"}</span></> : null}
              </span>
            </div>

            <div className="rs-cards" style={{ marginBottom: 14 }}>
              <div className="rs-card-btn" style={{ cursor: "default" }}>
                <h3 className="rs-card-title">Class Teacher Comment</h3>
                <p className="rs-card-meta">{entry.teacher_comment || "-"}</p>
              </div>

              {entryCommentsOnly && entry.result_template?.show_comments_only_behaviour === false ? null : (entry.behaviour_traits || []).map((trait) => (
                <div key={trait.label} className="rs-card-btn" style={{ cursor: "default" }}>
                  <h3 className="rs-card-title">{trait.label}</h3>
                  <p className="rs-card-meta">{displayBehaviourValue(trait)}</p>
                </div>
              ))}
            </div>

            <div className="rs-table-wrap">
              <table className={`rs-table${entryCommentsOnly ? " rs-table--comments" : ""}${usesClassicPreview ? " rs-table--classic" : ""}`}>
                <thead>
                  <tr>
                    <th>Subject</th>
                    {entryCommentsOnly ? (<><th>Teacher's Observation</th></>) : entry.result_type === "cumulative" ? (
                      <>
                        <th>First Term</th>
                        <th>Second Term</th>
                        <th>Third Term</th>
                        <th>Average</th>
                      </>
                    ) : (
                      <>
                        {showThirdTermPreviousTotals ? (
                          <>
                            {entryCaIndices.map((idx) => (
                              <th key={`ca-head-${idx}`}>
                                {entry.assessment_schema?.ca_labels?.[idx] || `CA${idx + 1}`}
                              </th>
                            ))}
                            <th>Third Term Exam</th>
                            {usesClassicPreview ? (<>{Array.from({ length: 5 }, (_, index) => <th key={`classic-psy-head-${index}`}>{entry.assessment_schema?.psychomotor_labels?.[index] || `P${index + 1}`} ({entry.assessment_schema?.psychomotor_maxes?.[index] ?? 0})</th>)}<th>{entry.assessment_schema?.quiz_label || "Quiz"} ({entry.assessment_schema?.quiz_max ?? 0})</th><th>{entry.assessment_schema?.note_copying_label || "Note Copying"} ({entry.assessment_schema?.note_copying_max ?? 0})</th></>) : null}
                            <th>First Term Total</th>
                            <th>Second Term Total</th>
                            <th>Total Score</th>
                            <th>Total Average</th>
                          </>
                        ) : (
                          <>
                            <th>CA</th>
                            <th>Exam</th>
                            {usesClassicPreview ? (<>{Array.from({ length: 5 }, (_, index) => <th key={`classic-psy-head-${index}`}>{entry.assessment_schema?.psychomotor_labels?.[index] || `P${index + 1}`} ({entry.assessment_schema?.psychomotor_maxes?.[index] ?? 0})</th>)}<th>{entry.assessment_schema?.quiz_label || "Quiz"} ({entry.assessment_schema?.quiz_max ?? 0})</th><th>{entry.assessment_schema?.note_copying_label || "Note Copying"} ({entry.assessment_schema?.note_copying_max ?? 0})</th></>) : null}
                            <th>Total</th>
                            <th>Min</th>
                            <th>Max</th>
                            <th>Class Ave</th>
                            <th>Position</th>
                          </>
                        )}
                      </>
                    )}
                    {!entryCommentsOnly ? <><th>Grade</th><th>Remark</th></> : null}
                  </tr>
                </thead>
                <tbody>
                  {(entry.rows || []).map((row) => (
                    <tr key={row.term_subject_id}>
                      <td>{row.subject_name}</td>
                      {entryCommentsOnly ? (<td className="rs-teacher-comment">{row.teacher_comment || "No observation entered yet."}</td>) : entry.result_type === "cumulative" ? (
                        <>
                          <td>{asDash(row.first_term_total)}</td>
                          <td>{asDash(row.second_term_total)}</td>
                          <td>{asDash(row.third_term_total)}</td>
                          <td>{asDash(row.average)}</td>
                        </>
                      ) : (
                        <>
                          {showThirdTermPreviousTotals ? (
                            <>
                              {entryCaIndices.map((idx) => (
                                <td key={`ca-cell-${row.term_subject_id}-${idx}`}>
                                  {asDash(row.ca_breakdown?.[idx])}
                                </td>
                              ))}
                              <td>{asDash(row.exam)}</td>
                              {usesClassicPreview ? (<>{classicComponentCells(row).map((value, componentIndex) => <td key={`classic-psy-${row.term_subject_id}-${componentIndex}`}>{value}</td>)}<td>{asDash(row.classic_components?.quiz)}</td><td>{asDash(row.classic_components?.note_copying)}</td></>) : null}
                              <td>{asDash(row.first_term_total)}</td>
                              <td>{asDash(row.second_term_total)}</td>
                              <td>{asDash(row.combined_total_score)}</td>
                              <td>{asDash(row.combined_average)}</td>
                            </>
                          ) : (
                            <>
                              <td>{asDash(row.ca)}</td>
                              <td>{asDash(row.exam)}</td>
                              {usesClassicPreview ? (<>{classicComponentCells(row).map((value, componentIndex) => <td key={`classic-psy-${row.term_subject_id}-${componentIndex}`}>{value}</td>)}<td>{asDash(row.classic_components?.quiz)}</td><td>{asDash(row.classic_components?.note_copying)}</td></>) : null}
                              <td>{asDash(row.total)}</td>
                              <td>{asDash(row.min_score)}</td>
                              <td>{asDash(row.max_score)}</td>
                              <td>{row.is_graded ? formatMaybeNumber(row.class_average) : "-"}</td>
                              <td>{row.position_label || "-"}</td>
                            </>
                          )}
                        </>
                      )}
                      {!entryCommentsOnly ? <><td>{asDash(showThirdTermPreviousTotals ? row.third_term_combined_grade || row.grade : row.grade)}</td><td>{asDash(showThirdTermPreviousTotals ? row.third_term_combined_remark || row.remark : row.remark)}</td></> : null}
                    </tr>
                  ))}
                  {(entry.rows || []).length === 0 ? (
                    <tr>
                      <td colSpan={entryCommentsOnly ? 2 : entry.result_type === "cumulative" ? 7 : (showThirdTermPreviousTotals ? entryCaIndices.length + 8 : 10) + (usesClassicPreview ? 7 : 0)}>No records found for this student and term.</td>
                    </tr>
                  ) : null}
                </tbody>
              </table>
            </div>
          </>
        ) : null}
      </section>
    </div>
  );
}
