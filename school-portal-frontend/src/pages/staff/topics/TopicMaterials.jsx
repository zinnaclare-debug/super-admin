import { useEffect, useState } from "react";
import { useLocation, useNavigate, useParams } from "react-router-dom";
import api from "../../../services/api";
import StaffFeatureLayout from "../../../components/StaffFeatureLayout";
import onlineTestArt from "../../../assets/topics/online-test.svg";
import bloggingArt from "../../../assets/topics/blogging.svg";
import "../../shared/TopicsShowcase.css";
import "./TopicMaterials.css";

export default function TopicMaterials() {
  const navigate = useNavigate();
  const { termSubjectId } = useParams();
  const location = useLocation();

  const [materials, setMaterials] = useState([]);
  const [loading, setLoading] = useState(true);
  const [deletingId, setDeletingId] = useState(null);

  const [title, setTitle] = useState("");
  const [file, setFile] = useState(null);
  const [uploading, setUploading] = useState(false);

  const meta = location.state;

  const load = async () => {
    setLoading(true);
    try {
      const res = await api.get(`/api/staff/topics/subjects/${termSubjectId}/materials`);
      setMaterials(res.data.data || []);
    } catch (e) {
      alert(e?.response?.data?.message || "Failed to load materials");
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    load();
  }, [termSubjectId]);

  const upload = async (e) => {
    e.preventDefault();
    if (!file) return alert("Choose a file (PDF/DOC/DOCX)");

    const fd = new FormData();
    if (title) fd.append("title", title);
    fd.append("file", file);

    setUploading(true);
    try {
      await api.post(`/api/staff/topics/subjects/${termSubjectId}/materials`, fd, {
        headers: { "Content-Type": "multipart/form-data" },
      });
      setTitle("");
      setFile(null);
      await load();
      alert("Uploaded");
    } catch (e2) {
      alert(e2?.response?.data?.message || "Upload failed");
    } finally {
      setUploading(false);
    }
  };

  const deleteMaterial = async (id) => {
    const ok = window.confirm("Delete this material? This cannot be undone.");
    if (!ok) return;

    setDeletingId(id);
    try {
      await api.delete(`/api/staff/topics/subjects/${termSubjectId}/materials/${id}`);
      setMaterials((prev) => prev.filter((m) => m.id !== id));
    } catch (e) {
      alert(e?.response?.data?.message || "Delete failed");
    } finally {
      setDeletingId(null);
    }
  };

  return (
    <StaffFeatureLayout
      title="Subject Materials"
      subtitle={meta ? `${meta.subject_name} - ${meta.class_name} (${meta.term_name})` : ""}
      showBack={false}
      showHeader={false}
    >
      <div className="tpm-page">
        <section className="tpm-hero">
          <div className="tpm-hero-copy">
            <button type="button" className="academic-inner__back-btn tpm-back-btn" onClick={() => navigate(-1)}>
              Back
            </button>
            <span className="tps-pill">Topic materials</span>
            <h2>{meta?.subject_name || "Subject materials"}</h2>
            <p>{meta ? `${meta.class_name || "Class"} · ${meta.term_name || "Current term"}` : "Manage files for this subject."}</p>
          </div>
          <div className="tpm-hero-art tps-hero-art" aria-hidden="true">
            <div className="tps-art tps-art--main">
              <img src={onlineTestArt} alt="" />
            </div>
            <div className="tps-art tps-art--alt">
              <img src={bloggingArt} alt="" />
            </div>
          </div>
        </section>

        <section className="tpm-upload-card">
          <div className="tpm-section-heading">
            <div>
              <span className="tpm-kicker">Resource library</span>
              <h3>Upload a topic resource</h3>
            </div>
            <span className="tpm-file-note">PDF, DOC, or DOCX</span>
          </div>

          <form onSubmit={upload} className="tpm-upload-form">
            <input className="tpm-input" value={title} onChange={(e) => setTitle(e.target.value)} placeholder="Title (optional)" />
            <label className="tpm-file-input">
              <span>{file?.name || "Choose a document"}</span>
              <input
                type="file"
                accept=".pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                onChange={(e) => setFile(e.target.files?.[0] || null)}
              />
            </label>
            <button className="tpm-upload-button" type="submit" disabled={uploading}>
              {uploading ? "Uploading..." : "Upload resource"}
            </button>
          </form>
        </section>

        <section className="tpm-library-card">
          <div className="tpm-section-heading">
            <div>
              <span className="tpm-kicker">Published resources</span>
              <h3>Topic files</h3>
            </div>
            <span className="tpm-count">{materials.length} file{materials.length === 1 ? "" : "s"}</span>
          </div>
          {loading ? (
            <p className="tpm-state">Loading materials...</p>
          ) : (
            <div className="tpm-table-scroll"><table className="tpm-table">
              <thead>
                <tr>
                  <th style={{ width: 70 }}>S/N</th>
                  <th>Title</th>
                  <th>File</th>
                  <th style={{ width: 140 }}>Action</th>
                </tr>
              </thead>
              <tbody>
                {materials.map((m, idx) => (
                  <tr key={m.id}>
                    <td>{idx + 1}</td>
                    <td>{m.title || m.original_name || "-"}</td>
                    <td>{m.original_name || m.file_path}</td>
                    <td>
                      <div className="tpm-actions">
                        <a href={m.file_url} target="_blank" rel="noreferrer">View / Download</a>
                        <button className="tpm-delete-button" type="button" onClick={() => deleteMaterial(m.id)} disabled={deletingId === m.id}>
                          {deletingId === m.id ? "Deleting..." : "Delete"}
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
                {materials.length === 0 && (
                  <tr>
                    <td className="tpm-empty" colSpan="4">No materials uploaded yet.</td>
                  </tr>
                )}
              </tbody>
            </table></div>
          )}
        </section>
      </div>
    </StaffFeatureLayout>
  );
}
