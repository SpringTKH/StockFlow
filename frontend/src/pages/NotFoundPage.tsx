import { Link } from 'react-router-dom';

function NotFoundPage() {
  return (
    <section className="page page--centered">
      <p className="eyebrow">404</p>
      <h1>Page not found</h1>
      <Link className="button button--primary" to="/">
        Return home
      </Link>
    </section>
  );
}

export default NotFoundPage;
