import { useEffect, useMemo, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import api from "../../../services/api";
import AcademicPageShell from "./AcademicPageShell";

const BULK_SUBJECT_ROWS = 20;
const createEmptyBulkRows = () =>
  Array.from({ length: BULK_SUBJECT_ROWS }, () => ({ name: "", code: "" }));

export default function ClassSubjects() {
  const { classId } = useParams();
  const navigate = useNavigate();

  const [cls, setCls] = useState(null);
  const [terms, setTerms] = useState([]);
  const [selectedTermId, setSelectedTermId] = useState(null);
  const [subjects, setSubjects] = useState([]);
  const [loading, setLoading] = useState(true);
  const [createTermIds, setCreateTermIds] = useState([]);
  const [retiringSubject, setRetiringSubject] = useState(null);
  const [retireTermIds, setRetireTermIds] = useState([]);
  const [retiring, setRetiring] = useState(false);
  const [restoringSubjectId, setRestoringSubjectId] = useState(null);

  // create modal-ish section
  const [bulkSubjects, setBulkSubjects] = useState(createEmptyBulkRows);
  const [creating, setCreating] = useState(false);
  const [editingSubject, setEditingSubject] = useState(null);
  const [editSubjectName, setEditSubjectName] = useState("");
  const [editSubjectCode, setEditSubjectCode] = useState("");
  const [savingEdit, setSavingEdit] = useState(false);

  const loadTerms = async () => {
    const res = await api.get(`/api/school-admin/classes/${classId}/terms`);
    setCls(res.data.data.class);
    const t = res.data.data.terms || [];
    setTerms(t);
    const currentTerm = t.find((term) => term.is_current) || t[0];
    if (!selectedTermId && currentTerm) setSelectedTermId(currentTerm.id);
    if (currentTerm) setCreateTermIds((previous) => previous.length ? previous : [currentTerm.id]);
  };

  const loadSubjects = async (termId) => {
    if (!termId) return;
    const res = await api.get(`/api/school-admin/classes/${classId}/terms/${termId}/subjects`);
    setSubjects(res.data.data || []);
  };

  const loadAll = async () => {
    setLoading(true);
    try {
      await loadTerms();
    } catch (e) {
      alert("Failed to load class terms");
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { loadAll(); }, [classId]);

  useEffect(() => {
    if (selectedTermId) loadSubjects(selectedTermId);
  }, [selectedTermId]);

  const termName = useMemo(() => {
    return terms.find(t => t.id === selectedTermId)?.name || "Term";
  }, [terms, selectedTermId]);

  const updateBulkSubject = (index, field, value) => {
    setBulkSubjects((prev) =>
      prev.map((item, i) => (i === index ? { ...item, [field]: value } : item))
    );
  };

  const createSubject = async () => {
    const payloadSubjects = bulkSubjects
      .map((row) => ({
        name: String(row.name || "").trim(),
        code: String(row.code || "").trim(),
      }))
      .filter((row) => row.name !== "")
      .map((row) => ({
        name: row.name,
        code: row.code || null,
      }));

    if (payloadSubjects.length === 0) return alert("Enter at least one subject name");

    setCreating(true);
    try {
      const res = await api.post(`/api/school-admin/classes/${classId}/subjects`, {
        subjects: payloadSubjects,
        term_ids: createTermIds,
      });

      setBulkSubjects(createEmptyBulkRows());
      await loadSubjects(selectedTermId);
      alert(res.data?.message || "Subject saved!");
    } catch (e) {
      console.error('createSubject error', e);
      const msg = e?.response?.data?.message || e.message || 'Failed to save subject';
      alert(msg);
    } finally {
      setCreating(false);
    }
  };

  const startEditSubject = (subject) => {
    setEditingSubject(subject);
    setEditSubjectName(subject?.name || "");
    setEditSubjectCode(subject?.code || "");
  };

  const cancelEditSubject = () => {
    setEditingSubject(null);
    setEditSubjectName("");
    setEditSubjectCode("");
  };

  const saveEditedSubject = async () => {
    if (!editingSubject?.id) return;
    if (!editSubjectName.trim()) return alert("Enter subject name");

    setSavingEdit(true);
    try {
      const res = await api.patch(`/api/school-admin/subjects/${editingSubject.id}`, {
        name: editSubjectName.trim(),
        code: editSubjectCode.trim() || null,
      });

      alert(res.data?.message || "Subject updated");
      await loadSubjects(selectedTermId);
      cancelEditSubject();
    } catch (e) {
      alert(e?.response?.data?.message || "Failed to update subject");
    } finally {
      setSavingEdit(false);
    }
  };

  const currentTermIndex = terms.findIndex((term) => term.is_current);
  const manageableTerms = useMemo(
    () => terms.filter((_, index) => currentTermIndex < 0 || index >= currentTermIndex),
    [terms, currentTermIndex]
  );

  const toggleTerm = (setter, termId) => {
    setter((previous) => (
      previous.includes(termId)
        ? previous.filter((id) => id !== termId)
        : [...previous, termId]
    ));
  };

  const startRetirement = (subject) => {
    if (!subject?.id) return;
    const defaultTermId = manageableTerms.some((term) => term.id === selectedTermId)
      ? selectedTermId
      : manageableTerms[0]?.id;
    setRetiringSubject(subject);
    setRetireTermIds(defaultTermId ? [defaultTermId] : []);
  };

  const retireSubject = async () => {
    if (!retiringSubject?.id) return;
    if (!retireTermIds.length) return alert("Choose at least one current or future term");

    setRetiring(true);
    try {
      const res = await api.patch(
        `/api/school-admin/classes/${classId}/subjects/${retiringSubject.id}/retirement`,
        { term_ids: retireTermIds }
      );
      alert(res.data?.message || "Subject retired");
      await loadSubjects(selectedTermId);
      setRetiringSubject(null);
    } catch (e) {
      alert(e?.response?.data?.message || "Failed to retire subject");
    } finally {
      setRetiring(false);
    }
  };

  const restoreSubject = async (subject) => {
    if (!subject?.id || !selectedTermId) return;

    setRestoringSubjectId(subject.id);
    try {
      const res = await api.patch(
        `/api/school-admin/classes/${classId}/subjects/${subject.id}/restoration`,
        { term_ids: [selectedTermId] }
      );
      alert(res.data?.message || "Subject restored");
      await loadSubjects(selectedTermId);
    } catch (e) {
      alert(e?.response?.data?.message || "Failed to restore subject");
    } finally {
      setRestoringSubjectId(null);
    }
  };

  if (loading) return <p>Loading...</p>;

  return (
    <AcademicPageShell
      pill="Class Subjects"
      title={`${cls?.name || "Class"} subjects`}
      subtitle="Create subjects for the terms you choose, then manage students, CBT publishing, and term subject records from this page."
      meta={[termName, `${subjects.length} subjects`, `${terms.length} terms`]}
    >
      <div className="academic-inner__toolbar">
        <div>
          <h3>{termName} Courses</h3>
          <p>Select a term to view and manage the subjects available in that term.</p>
        </div>
        <button className="academic-inner__back-btn" type="button" onClick={() => navigate(-1)}>
          Back
        </button>
      </div>

      <div className="academic-inner__chip-row">
        {terms.map((t) => (
          <button
            key={t.id}
            onClick={() => setSelectedTermId(t.id)}
            className={`academic-inner__chip${selectedTermId === t.id ? " academic-inner__chip--active" : ""}`}
          >
            {t.name}
          </button>
        ))}
      </div>

      <div className="payx-card academic-inner__card">
        <div className="academic-inner__table-wrap">
          <table className="payx-table academic-inner__table">
            <thead>
              <tr>
                <th style={{ width: 70 }}>S/N</th>
                <th>Course</th>
                <th style={{ width: 160 }}>Code</th>
                <th style={{ width: 110 }}>Status</th>
                <th style={{ width: 280 }}>Action</th>
              </tr>
            </thead>
            <tbody>
              {subjects.map((s, idx) => {
                const retired = Number(s.is_active) === 0;

                return (
                <tr className={retired ? "academic-inner__subject-row--retired" : ""} key={s.id}>
                  <td>{idx + 1}</td>
                  <td>{s.name}</td>
                  <td>{s.code || "-"}</td>
                  <td>
                    <span className={`academic-inner__subject-status${retired ? " academic-inner__subject-status--retired" : ""}`}>
                      {retired ? "Retired" : "Active"}
                    </span>
                  </td>
                  <td>
                    <div className="academic-inner__action-cell">
                      {retired ? (
                        <button
                          className="payx-btn academic-inner__restore"
                          onClick={() => restoreSubject(s)}
                          disabled={restoringSubjectId === s.id || !selectedTermId}
                        >
                          {restoringSubjectId === s.id ? "Restoring..." : "Restore"}
                        </button>
                      ) : (
                        <>
                          <button
                            className="payx-btn payx-btn--soft"
                            onClick={() =>
                              navigate(`/school/admin/academics/classes/${classId}/terms/${selectedTermId}/subjects/${s.id}/cbt`)
                            }
                            disabled={!selectedTermId}
                          >
                            CBT
                          </button>
                          <button className="payx-btn payx-btn--soft" onClick={() => startEditSubject(s)}>Edit</button>
                          <button
                            className="payx-btn"
                            onClick={() =>
                              navigate(
                                `/school/admin/academics/classes/${classId}/terms/${selectedTermId}/subjects/${s.id}/students`
                              )
                            }
                            disabled={!selectedTermId}
                          >
                            Students
                          </button>
                          <button
                            className="payx-btn academic-inner__danger"
                            onClick={() => startRetirement(s)}
                          >
                            Retire
                          </button>
                        </>
                      )}
                    </div>
                  </td>
                </tr>
              )})}
              {subjects.length === 0 && (
                <tr>
                  <td colSpan="5">No courses yet for this term.</td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* create subject */}
      <div className="payx-card academic-inner__card">
        <h3 className="academic-inner__card-title">Create Subject</h3>
        <p className="academic-inner__muted">
          Choose where the new subjects should start. Past terms are protected and cannot be changed.
        </p>

        <fieldset className="academic-inner__term-picker">
          <legend>Apply to terms</legend>
          {manageableTerms.map((term) => (
            <label key={term.id} className="academic-inner__term-option">
              <input
                type="checkbox"
                checked={createTermIds.includes(term.id)}
                onChange={() => toggleTerm(setCreateTermIds, term.id)}
                disabled={creating}
              />
              <span>{term.name}{term.is_current ? " (Current)" : ""}</span>
            </label>
          ))}
        </fieldset>

        <div className="academic-inner__form-grid" style={{ marginTop: 12 }}>
          {bulkSubjects.map((row, idx) => (
            <div key={`bulk-subject-row-${idx}`} className="academic-inner__bulk-row">
              <input
                className="academic-inner__field"
                value={row.name}
                onChange={(e) => updateBulkSubject(idx, "name", e.target.value)}
                placeholder={`Subject ${idx + 1} name`}
              />
              <input
                className="academic-inner__field"
                value={row.code}
                onChange={(e) => updateBulkSubject(idx, "code", e.target.value)}
                placeholder="Short code (optional)"
              />
            </div>
          ))}
        </div>

        <div className="academic-inner__actions" style={{ marginTop: 12 }}>
          <button className="payx-btn" onClick={createSubject} disabled={creating || !createTermIds.length}>
            {creating ? "Saving..." : "Save Subjects"}
          </button>
          <button className="payx-btn payx-btn--soft" type="button" onClick={() => setBulkSubjects(createEmptyBulkRows())} disabled={creating}>
            Clear All
          </button>
        </div>
      </div>

      {editingSubject && (
        <div
          role="dialog"
          aria-modal="true"
          className="academic-inner__modal"
        >
          <div className="academic-inner__modal-card">
            <h3 className="academic-inner__card-title">Edit Subject</h3>
            <div className="academic-inner__actions" style={{ marginTop: 12 }}>
              <input
                className="academic-inner__field"
                value={editSubjectName}
                onChange={(e) => setEditSubjectName(e.target.value)}
                placeholder="Subject name"
              />
              <input
                className="academic-inner__field"
                value={editSubjectCode}
                onChange={(e) => setEditSubjectCode(e.target.value)}
                placeholder="Code (optional)"
              />
            </div>

            <div className="academic-inner__actions" style={{ marginTop: 12 }}>
              <button className="payx-btn" onClick={saveEditedSubject} disabled={savingEdit}>
                {savingEdit ? "Saving..." : "Save Changes"}
              </button>
              <button className="payx-btn payx-btn--soft" onClick={cancelEditSubject} disabled={savingEdit}>
                Cancel
              </button>
            </div>
          </div>
        </div>
      )}

      {retiringSubject && (
        <div role="dialog" aria-modal="true" className="academic-inner__modal">
          <div className="academic-inner__modal-card">
            <h3 className="academic-inner__card-title">Retire {retiringSubject.name}</h3>
            <p className="academic-inner__muted">
              Retiring hides this subject from live staff score entry for the selected terms. No past result, CBT, material, or report will be deleted.
            </p>

            <fieldset className="academic-inner__term-picker">
              <legend>Retire from</legend>
              {manageableTerms.map((term) => (
                <label key={term.id} className="academic-inner__term-option">
                  <input
                    type="checkbox"
                    checked={retireTermIds.includes(term.id)}
                    onChange={() => toggleTerm(setRetireTermIds, term.id)}
                    disabled={retiring}
                  />
                  <span>{term.name}{term.is_current ? " (Current)" : ""}</span>
                </label>
              ))}
            </fieldset>

            <div className="academic-inner__actions" style={{ marginTop: 16 }}>
              <button className="payx-btn academic-inner__danger" onClick={retireSubject} disabled={retiring || !retireTermIds.length}>
                {retiring ? "Retiring..." : "Retire Subject"}
              </button>
              <button className="payx-btn payx-btn--soft" onClick={() => setRetiringSubject(null)} disabled={retiring}>
                Cancel
              </button>
            </div>
          </div>
        </div>
      )}
    </AcademicPageShell>
  );
}
