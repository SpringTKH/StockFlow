import type { ReactNode } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { useAuth } from '../../app/useAuth';

function PublicLayout({ children }: { children: ReactNode }) {
  const { status } = useAuth();
  const { pathname } = useLocation();

  return (
    <div className="public-shell">
      <header className="public-header">
        <Link className="public-brand" to="/products">
          <span className="brand-mark" aria-hidden="true">
            SF
          </span>
          <span className="brand-name">StockFlow</span>
        </Link>
        <nav className="public-navigation" aria-label="Primary navigation">
          <Link to="/products" aria-current={pathname === '/products' ? 'page' : undefined}>
            Products
          </Link>
          {status === 'unauthenticated' && (
            <>
              <Link className="button button--secondary" to="/login">
                Sign in
              </Link>
              <Link className="button button--primary" to="/register">
                Register
              </Link>
            </>
          )}
        </nav>
      </header>
      <main className="public-content">{children}</main>
    </div>
  );
}

export default PublicLayout;
