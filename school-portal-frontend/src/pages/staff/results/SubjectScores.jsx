import { useEffect, useMemo, useState } from "react";
import { useParams } from "react-router-dom";
import api from "../../../services/api";
import StaffFeatureLayout from "../../../components/StaffFeatureLayout";
import scoreStudioArt from "../../../assets/class-progress-sharing-knowledge.svg";
import "./SubjectScores.css";

const DEFAULT_SCHEMA = {
  ca_maxes: [30, 0, 0, 0, 0],
  ca_labels: ["CA1", "CA2", "CA3", "CA4", "CA5"],
  exam_max: 70,
  total_max: 100,
  layout: "compact",
  psychomotor_maxes: [0, 0, 0, 0, 0],
  psychomotor_labels: ["P1", "P2", "P3", "P4", "P5"],
  quiz_max: 0,
  quiz_label: "Quiz",
  note_copying_max: 0,
  note_copying_label: "Note Copying",
};

const DEFAULT_BEHAVIOUR_CRITERIA = Array.from({ length: 10 }, (_, index) => ({
  key: `criterion_${index + 1}`,
  label: `Criterion ${index + 1}`,
}));
const SCORE_TO_LETTER = ["-", "E", "D", "C", "B", "A"];
const LETTER_TO_SCORE = { E: 1, D: 2, C: 3, B: 4, A: 5 };
const DEFAULT_GRADING_SCHEMA = [
  { from: 0, to: 29, grade: "F", remark: "FAIL" },
  { from: 30, to: 39, grade: "E", remark: "NEEDS IMPROVEMENT" },
  { from: 40, to: 49, grade: "D", remark: "DEVELOPING" },
  { from: 50, to: 59, grade: "C", remark: "SATISFACTORY" },
  { from: 60, to: 69, grade: "B", remark: "GOOD" },
  { from: 70, to: 79, grade: "B+", remark: "VERY GOOD" },
  { from: 80, to: 89, grade: "A", remark: "EXCELLENT" },
  { from: 90, to: 100, grade: "A+", remark: "OUTSTANDING" },
];

const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const roundScore = (value) => Math.round(Number(value || 0) * 10) / 10;
const displayScore = (value) => {
  const score = Number(value);
  if (!Number.isFinite(score)) return "-";
  return score.toFixed(1).replace(/\.0$/, "");
};
const parseOneDecimalScore = (value) => {
  const raw = String(value ?? "").trim();
  if (!/^\d*(?:\.\d?)?$/.test(raw)) return null;
  const score = Number(raw || 0);
  return Number.isFinite(score) ? score : null;
};

const normalizeSchema = (schema) => {
  const raw = schema || {};
  const usesClassicComponents = raw.layout === "classic";
  const numeric = (value, fallback) => {
    const parsed = Number(value ?? fallback);
    return Number.isFinite(parsed) ? clamp(parsed, 0, 100) : fallback;
  };
  const caMaxes = Array.isArray(raw.ca_maxes) ? raw.ca_maxes : DEFAULT_SCHEMA.ca_maxes;
  const caLabels = Array.isArray(raw.ca_labels) ? raw.ca_labels : DEFAULT_SCHEMA.ca_labels;
  const psychomotorMaxes = Array.isArray(raw.psychomotor_maxes) ? raw.psychomotor_maxes : DEFAULT_SCHEMA.psychomotor_maxes;
  const normalizedCa = Array.from({ length: 5 }, (_, idx) => numeric(caMaxes[idx], 0));
  const normalizedLabels = Array.from({ length: 5 }, (_, idx) => String(caLabels[idx] || "").trim() || `CA${idx + 1}`);
  const normalizedPsychomotorMaxes = Array.from({ length: 5 }, (_, idx) => usesClassicComponents ? numeric(psychomotorMaxes[idx], 0) : 0);
  const psychomotorLabels = Array.from({ length: 5 }, (_, idx) => String(raw.psychomotor_labels?.[idx] || "").trim() || `P${idx + 1}`);

  return {
    ca_maxes: normalizedCa,
    ca_labels: normalizedLabels,
    exam_max: numeric(raw.exam_max, 100 - normalizedCa.reduce((sum, value) => sum + value, 0)),
    total_max: 100,
    layout: usesClassicComponents ? "classic" : "compact",
    classic_fixed_components: false,
    psychomotor_maxes: normalizedPsychomotorMaxes,
    psychomotor_labels: psychomotorLabels,
    quiz_max: usesClassicComponents ? numeric(raw.quiz_max, 0) : 0,
    quiz_label: String(raw.quiz_label || "Quiz").trim() || "Quiz",
    note_copying_max: usesClassicComponents ? numeric(raw.note_copying_max, 0) : 0,
    note_copying_label: String(raw.note_copying_label || "Note Copying").trim() || "Note Copying",
    comments_only: Boolean(raw.comments_only),
  };
};
const normalizeGradingSchema = (rows) => {
  const source = Array.isArray(rows) ? rows : [];
  const normalized = source
    .map((row) => ({
      from: Number(row?.from),
      to: Number(row?.to),
      grade: String(row?.grade || "").trim(),
      remark: String(row?.remark || "").trim(),
    }))
    .filter((row) => Number.isFinite(row.from) && Number.isFinite(row.to) && row.grade !== "")
    .sort((a, b) => a.from - b.from);

  return normalized.length ? normalized : DEFAULT_GRADING_SCHEMA;
};

const gradeFromTotal = (total, gradingSchema) => {
  const score = clamp(Number(total || 0), 0, 100);
  const match = gradingSchema.find((row) => score >= row.from && score <= row.to);
  return match?.grade || "-";
};

const activeCaIndices = (schema) => {
  const out = [];
  schema.ca_maxes.forEach((max, idx) => {
    if (Number(max) > 0) out.push(idx);
  });
  return out.length ? out : [0];
};

const normalizedClassicComponents = (row, schema) => {
  if (schema.layout !== "classic") return { psychomotor: [0, 0, 0, 0, 0], quiz: 0, note_copying: 0 };
  const saved = row?.classic_components;
  const hasSavedComponents = Array.isArray(saved?.psychomotor)
    || Object.prototype.hasOwnProperty.call(saved || {}, "quiz")
    || Object.prototype.hasOwnProperty.call(saved || {}, "note_copying");
  const initialized = Boolean(saved?._initialized);
  const legacyEmpty = hasSavedComponents
    && !initialized
    && (saved?.psychomotor || []).every((value) => Number(value || 0) === 0)
    && Number(saved?.quiz || 0) === 0
    && Number(saved?.note_copying || 0) === 0;
  if (!hasSavedComponents || legacyEmpty) {
    return {
      psychomotor: Array.from({ length: 5 }, (_, index) => Number(schema.psychomotor_maxes?.[index] || 0)),
      quiz: Number(schema.quiz_max || 0),
      note_copying: Number(schema.note_copying_max || 0),
      _initialized: false,
    };
  }

  return {
    psychomotor: Array.from({ length: 5 }, (_, index) => clamp(Number(saved?.psychomotor?.[index] || 0), 0, Number(schema.psychomotor_maxes?.[index] || 0))),
    quiz: clamp(Number(saved?.quiz || 0), 0, Number(schema.quiz_max || 0)),
    note_copying: clamp(Number(saved?.note_copying || 0), 0, Number(schema.note_copying_max || 0)),
    _initialized: initialized,
  };
};
const scoreTotal = (ca, exam, components, usesClassicComponents) => {
  const extras = usesClassicComponents
    ? components.psychomotor.reduce((sum, score) => sum + Number(score || 0), 0) + Number(components.quiz || 0) + Number(components.note_copying || 0)
    : 0;
  return roundScore(clamp(Number(ca || 0) + Number(exam || 0) + extras, 0, 100));
};

const normalizeRow = (row, schema, gradingSchema, usesClassicComponents = false) => {
  const rawBreakdown = Array.isArray(row.ca_breakdown) ? row.ca_breakdown : [];
  const breakdown = Array.from({ length: 5 }, (_, idx) => clamp(Number(rawBreakdown[idx] || 0), 0, schema.ca_maxes[idx] || 0));
  const ca = roundScore(breakdown.reduce((sum, score) => sum + score, 0));
  const exam = clamp(Number(row.exam || 0), 0, schema.exam_max);
  const classicComponents = normalizedClassicComponents(row, schema);
  const total = scoreTotal(ca, exam, classicComponents, usesClassicComponents);

  return {
    ...row,
    department_id: row?.department_id ? Number(row.department_id) : null,
    department_name: String(row?.department_name || "").trim(),
    ca_breakdown: breakdown,
    ca,
    exam,
    total,
    grade: gradeFromTotal(total, gradingSchema),
    classic_components: classicComponents,
  };
};

export default function SubjectScores() {
  const { termSubjectId, classId } = useParams();
  const isCommentsOnlySheet = Boolean(classId);

  const [schema, setSchema] = useState(DEFAULT_SCHEMA);
  const [gradingSchema, setGradingSchema] = useState(DEFAULT_GRADING_SCHEMA);
  const [rows, setRows] = useState([]);
  const [subjectName, setSubjectName] = useState("");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [resultsPublished, setResultsPublished] = useState(false);
  const [usesClassicComponents, setUsesClassicComponents] = useState(false);
  const [commentOnlyCriteria, setCommentOnlyCriteria] = useState([]);
  const [behaviourCriteria, setBehaviourCriteria] = useState(DEFAULT_BEHAVIOUR_CRITERIA);
  const [behaviourRatingFormat, setBehaviourRatingFormat] = useState("number");
  const [selectedDepartmentId, setSelectedDepartmentId] = useState("all");

  const departmentStorageKey = useMemo(() => `staff-results-department:${isCommentsOnlySheet ? `comments-only-${classId}` : termSubjectId}`, [classId, isCommentsOnlySheet, termSubjectId]);
  const caIndices = useMemo(() => activeCaIndices(schema), [schema]);
  const commentsOnly = Boolean(schema.comments_only);
  const caPattern = useMemo(
    () =>
      caIndices
        .map((idx) => `${schema.ca_labels?.[idx] || `CA${idx + 1}`}(${schema.ca_maxes[idx]})`)
        .join(" | ") + ` | EXAM(${schema.exam_max})`,
    [caIndices, schema]
  );

  const departmentOptions = useMemo(() => {
    const map = new Map();
    rows.forEach((row) => {
      if (!row.department_id || !row.department_name) return;
      if (!map.has(row.department_id)) {
        map.set(row.department_id, {
          id: String(row.department_id),
          name: row.department_name,
          count: 0,
        });
      }
      map.get(row.department_id).count += 1;
    });
    return Array.from(map.values()).sort((a, b) => a.name.localeCompare(b.name));
  }, [rows]);

  const filteredRows = useMemo(() => {
    if (selectedDepartmentId === "all") return rows;
    return rows.filter((row) => String(row.department_id || "") === String(selectedDepartmentId));
  }, [rows, selectedDepartmentId]);

  useEffect(() => {
    const savedDepartment = window.localStorage.getItem(departmentStorageKey);
    setSelectedDepartmentId(savedDepartment || "all");
  }, [departmentStorageKey]);

  useEffect(() => {
    if (selectedDepartmentId === "all") return;
    if (!departmentOptions.some((option) => option.id === String(selectedDepartmentId))) {
      setSelectedDepartmentId("all");
    }
  }, [departmentOptions, selectedDepartmentId]);

  useEffect(() => {
    if (selectedDepartmentId === "all") {
      window.localStorage.removeItem(departmentStorageKey);
      return;
    }

    window.localStorage.setItem(departmentStorageKey, String(selectedDepartmentId));
  }, [departmentStorageKey, selectedDepartmentId]);

  const load = async () => {
    setLoading(true);
    try {
      const endpoint = isCommentsOnlySheet
        ? `/api/staff/results/comments-only/classes/${classId}/students`
        : `/api/staff/results/subjects/${termSubjectId}/students`;
      const res = await api.get(endpoint);
      const data = res.data?.data || {};
      const normalizedSchema = normalizeSchema(data.assessment_schema);
      const normalizedGradingSchema = normalizeGradingSchema(data.grading_schema);
      const criteria = Array.isArray(data.comment_only_schema?.criteria) ? data.comment_only_schema.criteria : [];
      const behaviour = Array.isArray(data.behaviour_schema?.criteria) ? data.behaviour_schema.criteria : DEFAULT_BEHAVIOUR_CRITERIA;
      setSchema(normalizedSchema);
      setGradingSchema(normalizedGradingSchema);
      setCommentOnlyCriteria(criteria);
      setBehaviourCriteria(behaviour);
      setBehaviourRatingFormat(data.behaviour_rating_format === "letter" ? "letter" : "number");
      setSubjectName(String(data.subject_name || '').trim());
      setResultsPublished(Boolean(data.results_published));
      setUsesClassicComponents(Boolean(data.uses_classic_components));
      setRows((data.students || []).map((row) => (
        isCommentsOnlySheet
          ? { ...row, learning_observations: row.learning_observations || {}, ratings: row.ratings || {} }
          : normalizeRow(row, normalizedSchema, normalizedGradingSchema, Boolean(data.uses_classic_components))
      )));
    } catch (e) {
      alert(e.response?.data?.message || (isCommentsOnlySheet ? 'Failed to load the assessment sheet' : 'Failed to load students for this subject'));
      setSubjectName('');
      setResultsPublished(false);
      setUsesClassicComponents(false);
      setCommentOnlyCriteria([]);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, [classId, isCommentsOnlySheet, termSubjectId]);

  const updateCa = (studentId, caIndex, value) => {
    if (resultsPublished) return;
    setRows((prev) =>
      prev.map((row) => {
        if (row.student_id !== studentId) return row;
        const breakdown = Array.isArray(row.ca_breakdown)
          ? [...row.ca_breakdown]
          : [0, 0, 0, 0, 0];
        breakdown[caIndex] = value;
        const parsedScore = parseOneDecimalScore(value);
        if (parsedScore === null) return { ...row, ca_breakdown: breakdown };

        const maxScore = schema.ca_maxes[caIndex] || 0;
        const score = clamp(parsedScore, 0, maxScore);
        breakdown[caIndex] = score === parsedScore ? value : String(score);
        const values = breakdown.map((item, index) => {
          const parsed = parseOneDecimalScore(item);
          if (parsed === null) return Number(row.ca_breakdown?.[index] || 0);
          return clamp(parsed, 0, schema.ca_maxes[index] || 0);
        });
        const ca = roundScore(values.reduce((sum, item) => sum + item, 0));
        const exam = clamp(Number(row.exam || 0), 0, schema.exam_max);
        const total = scoreTotal(ca, exam, row.classic_components, usesClassicComponents);
        return { ...row, ca_breakdown: breakdown, ca, exam, total, grade: gradeFromTotal(total, gradingSchema) };
      })
    );
  };

  const updateExam = (studentId, value) => {
    if (resultsPublished) return;
    const parsedScore = parseOneDecimalScore(value);
    setRows((prev) =>
      prev.map((row) => {
        if (row.student_id !== studentId) return row;
        if (parsedScore === null) return { ...row, exam: value };
        const exam = clamp(parsedScore, 0, schema.exam_max);
        const examValue = exam === parsedScore ? value : String(exam);
        const ca = Number(row.ca || 0);
        const total = scoreTotal(ca, exam, row.classic_components, usesClassicComponents);
        return { ...row, exam: examValue, total, grade: gradeFromTotal(total, gradingSchema) };
      })
    );
  };
  const updateClassicComponent = (studentId, key, value, index = null) => {
    if (resultsPublished) return;
    setRows((prev) => prev.map((row) => {
      if (row.student_id !== studentId) return row;
      const parsedScore = Number(value);
      const maximum = index === null
        ? Number(schema[key === "quiz" ? "quiz_max" : "note_copying_max"] || 0)
        : Number(schema.psychomotor_maxes?.[index] || 0);
      const safeValue = Number.isFinite(parsedScore) ? clamp(Math.round(parsedScore), 0, maximum) : 0;
      const components = {
        ...row.classic_components,
        [key]: index === null
          ? safeValue
          : row.classic_components.psychomotor.map((score, scoreIndex) => scoreIndex === index ? safeValue : score),
        _initialized: true,
      };
      const total = scoreTotal(row.ca, Number(row.exam || 0), components, true);
      return { ...row, classic_components: components, total, grade: gradeFromTotal(total, gradingSchema) };
    }));
  };
  const updateLearningObservation = (studentId, key, value) => {
    if (resultsPublished) return;
    setRows((prev) => prev.map((row) => (
      row.student_id === studentId
        ? { ...row, learning_observations: { ...row.learning_observations, [key]: value } }
        : row
    )));
  };

  const updateBehaviourRating = (studentId, key, value) => {
    if (resultsPublished) return;
    setRows((prev) => prev.map((row) => (
      row.student_id === studentId
        ? { ...row, ratings: { ...row.ratings, [key]: value } }
        : row
    )));
  };

  const saveAll = async () => {
    if (resultsPublished) {
      alert('Results have been published. Staff can edit again after results are unpublished.');
      return;
    }

    setSaving(true);
    try {
      if (isCommentsOnlySheet) {
        await api.post(`/api/staff/results/comments-only/classes/${classId}/observations`, {
          rows: rows.map((row) => ({
            student_id: row.student_id,
            learning_observations: commentOnlyCriteria.reduce((observations, criterion) => ({
              ...observations,
              [criterion.key]: String(row.learning_observations?.[criterion.key] || '').trim(),
            }), {}),
            ratings: behaviourCriteria.reduce((ratings, criterion) => ({
              ...ratings,
              [criterion.key]: Number(row.ratings?.[criterion.key] || 0),
            }), {}),
          })),
        });
      } else {
        await api.post(`/api/staff/results/subjects/${termSubjectId}/scores`, {
          scores: rows.map((row) => ({
            student_id: row.student_id,
            ca_breakdown: Array.from({ length: 5 }, (_, idx) => Number(row.ca_breakdown?.[idx] || 0)),
            exam: Number(row.exam || 0),
            ...(usesClassicComponents ? { classic_components: { ...row.classic_components, _initialized: true } } : {}),
          })),
        });
      }
      alert(isCommentsOnlySheet ? 'Assessment observations and developmental ratings saved successfully' : 'Saved successfully');
    } catch (e) {
      const fieldErrors = Object.entries(e.response?.data?.errors || {}).flatMap(([field, messages]) => {
        const match = /^scores\.(\d+)\./.exec(field);
        const studentName = match ? rows[Number(match[1])]?.student_name : null;
        const values = Array.isArray(messages) ? messages : [messages];

        return values
          .filter(Boolean)
          .map((message) => studentName ? `${studentName}: ${message}` : message);
      });
      alert(fieldErrors.join("\n") || e.response?.data?.message || (isCommentsOnlySheet ? 'Failed to save assessment observations' : 'Failed to save scores'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <StaffFeatureLayout title={subjectName ? `Enter Results - ${subjectName}` : "Enter Results"}>
      <main className="staff-scores">
        <section className="staff-scores__hero">
          <div className="staff-scores__hero-copy">
            <span className="staff-scores__eyebrow">Score studio</span>
            <h2>{subjectName || "Student assessment"}</h2>
            <p>{commentsOnly ? "Record developmental ratings and written observations for every student in this class." : `Enter and review scores with the school's ${usesClassicComponents ? "classic" : "compact"} assessment pattern.`}</p>
            <div className="staff-scores__hero-tags">
              <span>{filteredRows.length} student{filteredRows.length === 1 ? "" : "s"}</span>
              <span>{commentsOnly ? "Assessment sheet" : `Total: ${schema.total_max}`}</span>
              {selectedDepartmentId !== "all" ? <span>Filtered class</span> : null}
            </div>
          </div>
          <div className="staff-scores__hero-art" aria-hidden="true">
            <div className="staff-scores__hero-orb staff-scores__hero-orb--one" />
            <div className="staff-scores__hero-orb staff-scores__hero-orb--two" />
            <img src={scoreStudioArt} alt="" />
          </div>
        </section>

        <section className="staff-scores__summary" aria-label="Assessment summary">
          <div className="staff-scores__summary-icon" aria-hidden="true">%</div>
          <div>
            <strong>{commentsOnly ? "Developmental assessment" : "Assessment pattern"}</strong>
            <p>{commentsOnly ? `${behaviourCriteria.length} developmental criteria and ${commentOnlyCriteria.length} learning areas are ready for entry.` : `${caPattern}. Total maximum: 100.`}</p>
          </div>
        </section>

        {!commentsOnly && usesClassicComponents ? <p className="staff-scores-classic-note">Psychomotor, Quiz and Note Copying start with the school&apos;s configured defaults. Adjust them for an individual student when needed; all components together must remain within 100 marks.</p> : null}
        {resultsPublished ? <div className="staff-scores__locked" role="status"><span aria-hidden="true">!</span>Results are published. Editing is locked until the school administrator unpublishes them.</div> : null}

        {departmentOptions.length > 0 ? (
          <section className="staff-scores__filters" aria-label="Student subclass filters">
            <span className="staff-scores__filters-label">Show</span>
            <div className="staff-scores__filter-list">
              <button type="button" className={selectedDepartmentId === "all" ? "is-active" : ""} onClick={() => setSelectedDepartmentId("all")}>All students <b>{rows.length}</b></button>
              {departmentOptions.map((option) => <button key={option.id} type="button" className={selectedDepartmentId === option.id ? "is-active" : ""} onClick={() => setSelectedDepartmentId(option.id)}>{option.name} <b>{option.count}</b></button>)}
            </div>
          </section>
        ) : null}

        <section className="staff-scores__workspace">
          <div className="staff-scores__workspace-head">
            <div>
              <span className="staff-scores__eyebrow">Entry register</span>
              <h3>{commentsOnly ? "Developmental ratings and learning-area observations" : "Enter student scores"}</h3>
              <p>{selectedDepartmentId === "all" ? `${filteredRows.length} students ready for entry.` : `${filteredRows.length} students shown from ${rows.length}.`}</p>
            </div>
            <button className="staff-scores__save" type="button" onClick={saveAll} disabled={saving || loading || rows.length === 0 || resultsPublished}>{saving ? "Saving..." : commentsOnly ? "Save assessment sheet" : "Save scores"}</button>
          </div>

          {loading ? <div className="staff-scores__loading">Loading the score register...</div> : (
            <>
              <p className="staff-scores__scroll-hint"><span aria-hidden="true">←</span> Swipe the score fields to the side. Student names stay in view.</p>
              <div className="table-scroll staff-scores-table-wrap" aria-label="Student score entry table">
            <table className={`staff-scores-table ${usesClassicComponents && !commentsOnly ? "staff-scores-table--classic" : ""} ${commentsOnly ? "staff-scores-table--observations" : ""}`} style={commentsOnly ? { minWidth: `${268 + Math.max(1, behaviourCriteria.length) * 94 + Math.max(1, commentOnlyCriteria.length) * 360}px` } : undefined}>
                  <thead>
                    <tr>
                      <th className="staff-scores-table__serial staff-scores-table__serial--head" style={{ width: 70 }} rowSpan={usesClassicComponents && !commentsOnly ? 2 : 1}>S/N</th>
                      <th className="staff-scores-table__student staff-scores-table__student--head" rowSpan={usesClassicComponents && !commentsOnly ? 2 : 1}>Student</th>
                      {commentsOnly ? <>
                        {behaviourCriteria.map((criterion) => <th key={criterion.key} className="staff-scores-table__behaviour-head">{criterion.label}</th>)}
                        {commentOnlyCriteria.map((criterion) => <th key={criterion.key} className="staff-scores-table__observation-head">{criterion.label}</th>)}
                      </> : <>
                        {caIndices.map((idx) => <th key={`ca-head-${idx}`} rowSpan={usesClassicComponents ? 2 : 1}>{schema.ca_labels?.[idx] || `CA${idx + 1}`} <small>/{schema.ca_maxes[idx]}</small></th>)}
                        <th rowSpan={usesClassicComponents ? 2 : 1}>CA total</th>
                        <th rowSpan={usesClassicComponents ? 2 : 1}>Exam <small>/{schema.exam_max}</small></th>
                        {usesClassicComponents ? <th colSpan="5" className="staff-scores-table__group-head">Psychomotor / Affective</th> : null}
                        {usesClassicComponents ? <th colSpan="2" className="staff-scores-table__group-head">Quiz / Note Copying</th> : null}
                        <th rowSpan={usesClassicComponents ? 2 : 1}>Total</th><th rowSpan={usesClassicComponents ? 2 : 1}>Grade</th>
                      </>}
                    </tr>
                    {usesClassicComponents && !commentsOnly ? <tr>
                      {schema.psychomotor_labels.map((label, index) => <th key={`psy-head-${index}`}>{label} <small>/{schema.psychomotor_maxes[index]}</small></th>)}
                      <th>{schema.quiz_label} <small>/{schema.quiz_max}</small></th><th>{schema.note_copying_label} <small>/{schema.note_copying_max}</small></th>
                    </tr> : null}
                  </thead>
                  <tbody>
                    {filteredRows.map((row, rowIndex) => <tr key={row.student_id}>
                      <td className="staff-scores-table__serial">{rowIndex + 1}</td>
                      <td className="staff-scores-table__student"><strong>{row.student_name}</strong>{row.department_name ? <small>{row.department_name}</small> : null}</td>
                      {commentsOnly ? <>
                        {behaviourCriteria.map((criterion) => {
                          const format = row.behaviour_rating_format || behaviourRatingFormat;
                          const score = Number(row.ratings?.[criterion.key] || 0);
                          return <td key={`${row.student_id}-${criterion.key}`} className="staff-scores-table__behaviour-cell">
                            {format === "letter" ? <select className="staff-score-input" value={SCORE_TO_LETTER[score] || "-"} onChange={(e) => updateBehaviourRating(row.student_id, criterion.key, e.target.value === "-" ? 0 : LETTER_TO_SCORE[e.target.value])} disabled={resultsPublished} aria-label={`${row.student_name} ${criterion.label} rating`}><option value="-">-</option>{Object.keys(LETTER_TO_SCORE).map((letter) => <option key={letter} value={letter}>{letter}</option>)}</select> : <input className="staff-score-input" type="number" min="0" max="5" inputMode="numeric" value={score} onChange={(e) => updateBehaviourRating(row.student_id, criterion.key, Math.max(0, Math.min(5, Number(e.target.value || 0))))} disabled={resultsPublished} aria-label={`${row.student_name} ${criterion.label} rating`} />}
                          </td>;
                        })}
                        {commentOnlyCriteria.map((criterion) => <td key={`${row.student_id}-${criterion.key}`} className="staff-scores-table__observation-cell"><textarea value={row.learning_observations?.[criterion.key] || ""} onChange={(e) => updateLearningObservation(row.student_id, criterion.key, e.target.value)} disabled={resultsPublished} maxLength={1000} rows={3} placeholder="Write observation" aria-label={`${row.student_name} ${criterion.label} observation`} /></td>)}
                      </> : <>
                        {caIndices.map((idx) => <td key={`ca-input-${row.student_id}-${idx}`}><input className="staff-score-input" type="number" step="0.1" inputMode="decimal" value={row.ca_breakdown?.[idx] ?? 0} min="0" max={schema.ca_maxes[idx]} onChange={(e) => updateCa(row.student_id, idx, e.target.value)} disabled={resultsPublished} aria-label={`${row.student_name} ${schema.ca_labels?.[idx] || `CA${idx + 1}`} score`} /></td>)}
                        <td className="staff-scores-table__calculated">{displayScore(row.ca)}</td>
                        <td><input className="staff-score-input" type="number" step="0.1" inputMode="decimal" value={row.exam} min="0" max={schema.exam_max} onChange={(e) => updateExam(row.student_id, e.target.value)} disabled={resultsPublished} aria-label={`${row.student_name} examination score`} /></td>
                        {usesClassicComponents ? row.classic_components.psychomotor.map((value, index) => <td key={`psy-${row.student_id}-${index}`}><input className="staff-score-input" type="number" step="1" inputMode="numeric" value={value} min="0" max={schema.psychomotor_maxes[index]} onChange={(e) => updateClassicComponent(row.student_id, "psychomotor", e.target.value, index)} disabled={resultsPublished} aria-label={`${row.student_name} ${schema.psychomotor_labels[index]} score`} /></td>) : null}
                        {usesClassicComponents ? <td><input className="staff-score-input" type="number" step="1" inputMode="numeric" value={row.classic_components.quiz} min="0" max={schema.quiz_max} onChange={(e) => updateClassicComponent(row.student_id, "quiz", e.target.value)} disabled={resultsPublished} aria-label={`${row.student_name} ${schema.quiz_label} score`} /></td> : null}
                        {usesClassicComponents ? <td><input className="staff-score-input" type="number" step="1" inputMode="numeric" value={row.classic_components.note_copying} min="0" max={schema.note_copying_max} onChange={(e) => updateClassicComponent(row.student_id, "note_copying", e.target.value)} disabled={resultsPublished} aria-label={`${row.student_name} ${schema.note_copying_label} score`} /></td> : null}
                        <td className="staff-scores-table__total">{displayScore(row.total)}</td><td><span className="staff-scores-table__grade">{row.grade}</span></td>
                      </>}
                    </tr>)}
                    {filteredRows.length === 0 ? <tr><td colSpan={commentsOnly ? 2 + Math.max(1, behaviourCriteria.length) + Math.max(1, commentOnlyCriteria.length) : (usesClassicComponents ? 13 + caIndices.length : 6 + caIndices.length)} className="staff-scores-table__empty">{rows.length === 0 ? "No enrolled students found for this class and term." : "No students found for the selected subclass."}</td></tr> : null}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </section>
      </main>
    </StaffFeatureLayout>
  );
}

