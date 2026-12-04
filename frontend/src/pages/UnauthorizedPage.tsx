import { Link } from 'react-router-dom';

function UnauthorizedPage() {
  return (
    <section className="page page--centered">
      <p className="eyebrow">Access restricted</p>
      <h1>Access denied</h1>
      <p className="page-description">
        You do not have permission to access this page.
      </p>
      <div className="unauthorized-actions">
        <Link className="button button--primary" to="/">
          Return home
        </Link>
      </div>
    </section>
  );
}

export default UnauthorizedPage;
