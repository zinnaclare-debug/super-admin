import { useEffect, useMemo, useState } from "react";
import api from "../../services/api";
import onlineCalendarArt from "../../assets/class-progress-online-calendar.svg";
import sharingKnowledgeArt from "../../assets/class-progress-sharing-knowledge.svg";
import surveillanceArt from "../../assets/class-progress-surveillance.svg";
import "../staff/class-progress/ClassProgressHome.css";

const labelizeStatus = (value) =>
  String(value || "").toLowerCase() === "completed" ? "Completed" : "Incomplete";

const statusClass = (value) =>
  String(value || "").toLowerCase() === "completed" ? "is-complete" : "is-incomplete";

const classOptionLabel = (item) => {
  if (!item) return "";
  const departments = Array.isArray(item.departments) ? item.departments : [];
  if (item.class_teacher_name) return `${item.name} (${item.level}) - ${item.class_teacher_name}`;
  if (departments.length) return `${item.name} (${item.level}) - Department-led class`;
  return `${item.name} (${item.level}) - No class teacher assigned`;
};

export default function SchoolAdminClassProgress() {
  const [loading, setLoading] = useState(true);
  const [message, setMessage] = useState("");
  const [classes, setClasses] = useState([]);
  const [terms, setTerms] = useState([]);
  const [classId, setClassId] = useState("");
  const [termId, setTermId] = useState("");
  const [session, setSession] = useState(null);
  const [students, setStudents] = useState([]);
  const [summary, setSummary] = useState(null);
  const [selectedClassName, setSelectedClassName] = useState("");
  const [selectedClassLevel, setSelectedClassLevel] = useState("");
  const [selectedClassTeacherName, setSelectedClassTeacherName] = useState("");
  const [selectedClassDepartments, setSelectedClassDepartments] = useState([]);
  const [classPickerOpen, setClassPickerOpen] = useState(false);
  const [selectedTermName, setSelectedTermName] = useState("");

  const load = async (nextClassId = "", nextTermId = "") => {
    setLoading(true);
    setMessage("");
    try {
      const res = await api.get("/api/school-admin/class-progress", {
        params: {
          ...(nextClassId ? { class_id: nextClassId } : {}),
          ...(nextTermId ? { term_id: nextTermId } : {}),
        },
      });

      const data = res.data?.data;
      if (!data) {
        setClasses([]);
        setTerms([]);
        setStudents([]);
        setSummary(null);
        setSession(null);
        setSelectedClassName("");
        setSelectedClassLevel("");
        setSelectedClassTeacherName("");
        setSelectedClassDepartments([]);
        setSelectedTermName("");
        setMessage(res.data?.message || "No class progress data found.");
        return;
      }

      setClasses(Array.isArray(data.classes) ? data.classes : []);
      setTerms(Array.isArray(data.terms) ? data.terms : []);
      setClassId(String(data.selected_class_id || ""));
      setTermId(String(data.selected_term_id || ""));
      setSession(data.session || null);
      setStudents(Array.isArray(data.students) ? data.students : []);
      setSummary(data.summary || null);
      setSelectedClassName(data.selected_class_name || "");
      setSelectedClassLevel(data.selected_class_level || "");
      setSelectedClassTeacherName(data.selected_class_teacher_name || "");
      const selectedClass = (Array.isArray(data.classes) ? data.classes : []).find(
        (item) => String(item.id) === String(data.selected_class_id || "")
      );
      setSelectedClassDepartments(Array.isArray(selectedClass?.departments) ? selectedClass.departments : []);
      setSelectedTermName(data.selected_term_name || "");
    } catch (err) {
      setClasses([]);
      setTerms([]);
      setStudents([]);
      setSummary(null);
      setSession(null);
      setSelectedClassName("");
      setSelectedClassLevel("");
      setSelectedClassTeacherName("");
      setSelectedClassDepartments([]);
      setSelectedTermName("");
      setMessage(err?.response?.data?.message || "Failed to load class progress.");
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  const sessionLabel = useMemo(() => {
    if (!session) return "-";
    return session.session_name || session.academic_year || "-";
  }, [session]);

  const metricClasses = summary?.class_count ?? classes.length;
  const metricStudents = summary?.student_count ?? students.length;
  const metricResults = summary?.results_completed ?? 0;
  const metricComments = summary?.comments_completed ?? 0;
  const metricBehaviour = summary?.behaviour_completed ?? 0;

  return (
    <div className="ctp-page">
      <section className="ctp-hero">
        <div>
          <span className="ctp-pill">School Admin Progress</span>
          <h2>See every class completion from one control room</h2>
          <p className="ctp-subtitle">
            Choose any class and term to confirm whether student scores, class-teacher comments, and behaviour
            ratings have been completed before results are published.
          </p>
          <div className="ctp-metrics">
            <span>{loading ? "Loading..." : `${metricClasses} class${metricClasses === 1 ? "" : "es"}`}</span>
            <span>{loading ? "Loading..." : `${metricStudents} student${metricStudents === 1 ? "" : "s"}`}</span>
            <span>{loading ? "Updating..." : `${metricResults} results completed`}</span>
            <span>{loading ? "Updating..." : `${metricComments} comments completed`}</span>
            <span>{loading ? "Updating..." : `${metricBehaviour} behaviour ratings completed`}</span>
          </div>
        </div>

        <div className="ctp-hero-art" aria-hidden="true">
          <div className="ctp-art ctp-art--main">
            <img src={sharingKnowledgeArt} alt="" />
          </div>
          <div className="ctp-art ctp-art--spotlight">
            <img src={onlineCalendarArt} alt="" />
          </div>
          <div className="ctp-art ctp-art--students">
            <img src={surveillanceArt} alt="" />
          </div>
        </div>
      </section>

      <section className="ctp-panel">
        {message ? <p className="ctp-state ctp-state--warn">{message}</p> : null}

        <div className="ctp-filter-row">
          <div className="ctp-filter">
            <label htmlFor="ctp-admin-class">Class</label>
            <button
              id="ctp-admin-class"
              type="button"
              className="ctp-field ctp-class-picker__trigger"
              onClick={() => setClassPickerOpen(true)}
              disabled={loading || !classes.length}
              aria-haspopup="dialog"
              aria-expanded={classPickerOpen}
            >
              <span>{classOptionLabel(classes.find((item) => String(item.id) === String(classId))) || "Select class"}</span>
              <span aria-hidden="true">Choose</span>
            </button>
          </div>

          <div className="ctp-filter">
            <label htmlFor="ctp-admin-term">Term</label>
            <select
              id="ctp-admin-term"
              className="ctp-field"
              value={termId}
              onChange={async (e) => {
                const value = e.target.value;
                setTermId(value);
                await load(classId, value);
              }}
              disabled={loading || !terms.length}
            >
              <option value="">Select term</option>
              {terms.map((item) => (
                <option key={item.id} value={item.id}>
                  {item.name}
                </option>
              ))}
            </select>
          </div>
        </div>
      </section>

      <section className="ctp-panel">
        <details className="ctp-collapse" open>
          <summary className="ctp-collapse-summary">
            <div className="ctp-summary-copy">
              <strong>{selectedClassName || "Class Progress"}</strong>
              <div className="ctp-summary-tags">
                <span className="ctp-summary-tag">{selectedClassLevel || "Level pending"}</span>
                <span className="ctp-summary-tag">{sessionLabel}</span>
                <span className="ctp-summary-tag">{selectedTermName || "Current term"}</span>
                <span className="ctp-summary-tag">
                  {selectedClassTeacherName
                    ? `Class Teacher: ${selectedClassTeacherName}`
                    : selectedClassDepartments.length
                      ? "Department-led class"
                      : "No class teacher assigned"}
                </span>
              </div>
              {selectedClassDepartments.length ? (
                <div className="ctp-department-teacher-list">
                  {selectedClassDepartments.map((department) => (
                    <div className="ctp-department-teacher" key={department.id}>
                      <strong>{department.name}</strong>
                      <span>{department.class_teacher_name || "Teacher not assigned"}</span>
                    </div>
                  ))}
                </div>
              ) : null}
            </div>
            <span className="ctp-summary-toggle">Open table</span>
          </summary>

          {loading ? (
            <p className="ctp-state ctp-state--loading">Loading class progress...</p>
          ) : (
            <div className="ctp-table-wrap">
              <table className="ctp-table">
                <thead>
                  <tr>
                    <th style={{ width: 80 }}>S/N</th>
                    <th>Students</th>
                    <th style={{ width: 180 }}>Results</th>
                    <th style={{ width: 180 }}>Comments</th>
                    <th style={{ width: 210 }}>Behaviour Rating</th>
                  </tr>
                </thead>
                <tbody>
                  {students.map((student, index) => (
                    <tr key={student.student_id || index}>
                      <td>{student.sn || index + 1}</td>
                      <td>
                        <div className="ctp-student-cell">
                          <span className="ctp-student-name">{student.student_name}</span>
                          {student.department_name ? (
                            <span className="ctp-student-meta">{student.department_name}</span>
                          ) : null}
                        </div>
                      </td>
                      <td>
                        <span className={`ctp-status ${statusClass(student.result_status)}`}>
                          {labelizeStatus(student.result_status)}
                        </span>
                      </td>
                      <td>
                        <span className={`ctp-status ${statusClass(student.comment_status)}`}>
                          {labelizeStatus(student.comment_status)}
                        </span>
                      </td>
                      <td>
                        <span className={`ctp-status ${statusClass(student.behaviour_status)}`}>
                          {labelizeStatus(student.behaviour_status)}
                        </span>
                      </td>
                    </tr>
                  ))}
                  {!students.length ? (
                    <tr>
                      <td colSpan="5">No students found for the selected class and term.</td>
                    </tr>
                  ) : null}
                </tbody>
              </table>
            </div>
          )}
        </details>
      </section>

      {classPickerOpen ? (
        <div className="ctp-picker-modal" role="presentation" onMouseDown={() => setClassPickerOpen(false)}>
          <section
            className="ctp-picker-dialog"
            role="dialog"
            aria-modal="true"
            aria-label="Choose a class"
            onMouseDown={(event) => event.stopPropagation()}
          >
            <div className="ctp-picker-dialog__header">
              <div>
                <span className="ctp-pill">Class selection</span>
                <h3>Choose a class</h3>
              </div>
              <button type="button" className="ctp-picker-close" onClick={() => setClassPickerOpen(false)}>
                Close
              </button>
            </div>
            <div className="ctp-class-picker__options" role="listbox" aria-label="Class options">
              {classes.map((item) => {
                const departments = Array.isArray(item.departments) ? item.departments : [];
                const active = String(item.id) === String(classId);

                return (
                  <button
                    key={item.id}
                    type="button"
                    className={`ctp-class-picker__option${active ? " is-selected" : ""}`}
                    onClick={async () => {
                      setClassPickerOpen(false);
                      setClassId(String(item.id));
                      await load(item.id, termId);
                    }}
                    role="option"
                    aria-selected={active}
                  >
                    <span className="ctp-class-picker__class-name">{item.name}</span>
                    <span className="ctp-class-picker__level">{item.level}</span>
                    {item.class_teacher_name ? (
                      <span className="ctp-class-picker__teacher">Class teacher: {item.class_teacher_name}</span>
                    ) : null}
                    {departments.length ? (
                      <span className="ctp-class-picker__departments">
                        {departments.map((department) => (
                          <span className="ctp-class-picker__department" key={department.id}>
                            <strong>{department.name}</strong>
                            <span>{department.class_teacher_name || "Teacher not assigned"}</span>
                          </span>
                        ))}
                      </span>
                    ) : !item.class_teacher_name ? (
                      <span className="ctp-class-picker__teacher">Teacher not assigned</span>
                    ) : null}
                  </button>
                );
              })}
            </div>
          </section>
        </div>
      ) : null}
    </div>
  );
}
