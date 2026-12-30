import { useNavigate } from "react-router-dom";
import "./FeatureShell.css";

export default function FeatureShell({
  title = "",
  subtitle = "",
  showBack = false,
  showHeader = true,
  backOnly = false,
  children,
}) {
  const navigate = useNavigate();

  return (
    <div className="feature-shell">
      {showHeader ? (
        <div className={`feature-shell__header${backOnly ? " feature-shell__header--back-only" : ""}`}>
          {!backOnly ? (
            <div>
              <h2 className="feature-shell__title">{title}</h2>
              {subtitle ? <div className="feature-shell__subtitle">{subtitle}</div> : null}
            </div>
          ) : null}
          {showBack ? (
            <button className="academic-inner__back-btn" onClick={() => navigate(-1)}>
              Back
            </button>
          ) : null}
        </div>
      ) : null}

      <div className="feature-shell__content">{children}</div>
    </div>
  );
}
