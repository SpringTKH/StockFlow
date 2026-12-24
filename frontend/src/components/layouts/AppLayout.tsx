import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, matchPath, NavLink, Outlet, useLocation } from 'react-router-dom';
import { useAuth } from '../../app/useAuth';
import {
  CUSTOMER_ROUTE_ROLES,
  hasAnyEffectiveRole,
  INVENTORY_ROUTE_ROLES,
  type CanonicalRole,
} from '../../app/authorization';
import { ApiError } from '../../services/api/apiError';

type NavigationItem = {
  label: string;
  to: string;
  end?: boolean;
  allowedRoles?: readonly CanonicalRole[];
};

const navigationItems: readonly NavigationItem[] = [
  { label: 'Dashboard', to: '/', end: true },
  { label: 'Products', to: '/products' },
  { label: 'Categories', to: '/categories', end: true },
  {
    label: 'Inventory',
    to: '/inventory',
    end: true,
    allowedRoles: INVENTORY_ROUTE_ROLES.view,
  },
  {
    label: 'Transactions',
    to: '/inventory/transactions',
    end: true,
    allowedRoles: INVENTORY_ROUTE_ROLES.view,
  },
  {
    label: 'Orders',
    to: '/orders',
    allowedRoles: INVENTORY_ROUTE_ROLES.view,
  },
  {
    label: 'Cart',
    to: '/cart',
    end: true,
    allowedRoles: CUSTOMER_ROUTE_ROLES.commerce,
  },
  {
    label: 'Checkout',
    to: '/checkout',
    end: true,
    allowedRoles: CUSTOMER_ROUTE_ROLES.commerce,
  },
  {
    label: 'My Orders',
    to: '/orders',
    allowedRoles: CUSTOMER_ROUTE_ROLES.commerce,
  },
  {
    label: 'Account & Addresses',
    to: '/account',
    end: true,
    allowedRoles: CUSTOMER_ROUTE_ROLES.commerce,
  },
];

type AppLayoutProps = {
  children?: ReactNode;
};

function AppLayout({ children }: AppLayoutProps) {
  const { user, logout } = useAuth();
  const location = useLocation();
  const [isMobileNavOpen, setIsMobileNavOpen] = useState(false);
  const [isLoggingOut, setIsLoggingOut] = useState(false);
  const [logoutError, setLogoutError] = useState<string | null>(null);
  const logoutLock = useRef(false);
  const menuButtonRef = useRef<HTMLButtonElement>(null);
  const closeButtonRef = useRef<HTMLButtonElement>(null);

  const visibleNavigationItems = navigationItems.filter(
    (item) =>
      !item.allowedRoles ||
      hasAnyEffectiveRole(user?.roles, item.allowedRoles),
  );
  const isUnauthorizedPage = location.pathname === '/unauthorized';
  const isCategoriesPage = location.pathname === '/categories';
  const isProductsPage = location.pathname.startsWith('/products');
  const isProductListPage = location.pathname === '/products';
  const isProductCreatePage = location.pathname === '/products/create';
  const isProductEditPage = Boolean(matchPath('/products/:productId/edit', location.pathname));
  const isProductPricingPage = Boolean(matchPath('/products/:productId/prices', location.pathname));
  const isProductDetailPage = !isProductCreatePage &&
    Boolean(matchPath('/products/:productId', location.pathname));
  const isInventoryPage = location.pathname.startsWith('/inventory');
  const isInventoryListPage = location.pathname === '/inventory';
  const isInventoryTxPage = location.pathname === '/inventory/transactions';
  const isInventoryDetailPage = !isInventoryTxPage &&
    Boolean(matchPath('/inventory/:productId', location.pathname));
  const isOrdersPage = location.pathname.startsWith('/orders');
  const isOrderListPage = location.pathname === '/orders';
  const isOrderDetailPage = Boolean(matchPath('/orders/:orderId', location.pathname));
  const isStaffFulfilmentPage = Boolean(
    matchPath('/staff/orders/:orderId/fulfilment', location.pathname),
  );
  const isAccountPage = location.pathname === '/account';
  const isCartPage = location.pathname === '/cart';
  const isCheckoutPage = location.pathname === '/checkout';

  const pageTitle = isUnauthorizedPage
    ? 'Access denied'
    : isCategoriesPage
      ? 'Categories'
      : isProductsPage
        ? isProductPricingPage
          ? 'Product Pricing'
          : isProductDetailPage
            ? 'Product Details'
            : 'Products'
        : isInventoryPage
          ? isInventoryTxPage
            ? 'Transaction History'
            : isInventoryDetailPage
              ? 'Inventory Details'
              : 'Inventory'
          : isStaffFulfilmentPage
            ? 'Order Fulfilment'
            : isOrdersPage
              ? isOrderDetailPage
                ? 'Order Details'
                : 'Orders'
              : isAccountPage
                ? 'Account & Addresses'
                : isCartPage
                  ? 'Shopping Cart'
                  : isCheckoutPage
                    ? 'Checkout'
                    : 'Dashboard';

  useEffect(() => {
    if (!isMobileNavOpen) {
      return;
    }

    closeButtonRef.current?.focus();
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setIsMobileNavOpen(false);
        menuButtonRef.current?.focus();
      }
    };

    window.addEventListener('keydown', closeOnEscape);
    return () => window.removeEventListener('keydown', closeOnEscape);
  }, [isMobileNavOpen]);

  const closeMobileNavigation = () => {
    setIsMobileNavOpen(false);
    menuButtonRef.current?.focus();
  };

  const handleLogout = async () => {
    if (logoutLock.current) {
      return;
    }

    logoutLock.current = true;
    setIsLoggingOut(true);
    setLogoutError(null);

    try {
      await logout();
    } catch (error) {
      setLogoutError(
        error instanceof ApiError && error.status === 0
          ? 'Unable to reach StockFlow. Your session may still be active.'
          : 'Logout could not be completed. Please try again.',
      );
    } finally {
      logoutLock.current = false;
      setIsLoggingOut(false);
    }
  };

  return (
    <div className="dashboard-shell">
      {isMobileNavOpen && (
        <button
          className="dashboard-backdrop"
          type="button"
          aria-label="Close navigation"
          onClick={closeMobileNavigation}
        />
      )}
      <aside
        className={`dashboard-sidebar${isMobileNavOpen ? ' dashboard-sidebar--open' : ''}`}
        id="dashboard-sidebar"
        aria-label="Application sidebar"
      >
        <Link
          className="dashboard-brand"
          to="/"
          aria-label="StockFlow dashboard"
          onClick={() => {
            if (isMobileNavOpen) {
              closeMobileNavigation();
            }
          }}
        >
          <span className="brand-mark" aria-hidden="true">
            SF
          </span>
          <span className="brand-name">StockFlow</span>
        </Link>
        <button
          ref={closeButtonRef}
          className="dashboard-sidebar__close"
          type="button"
          aria-label="Close navigation"
          onClick={closeMobileNavigation}
        >
          Close
        </button>
        <p className="dashboard-sidebar__label">Workspace</p>
        <nav className="dashboard-navigation" aria-label="Primary navigation">
          {visibleNavigationItems.map((item) => (
            <NavLink
              key={`${item.to}-${item.label}`}
              className={({ isActive }) =>
                `dashboard-navigation__link${isActive ? ' dashboard-navigation__link--active' : ''}`
              }
              to={item.to}
              end={item.end}
              onClick={() => {
                if (isMobileNavOpen) {
                  closeMobileNavigation();
                }
              }}
            >
              {item.label}
            </NavLink>
          ))}
        </nav>
      </aside>

      <div className="dashboard-main">
        <header className="dashboard-topbar">
          <button
            ref={menuButtonRef}
            className="dashboard-menu-toggle"
            type="button"
            aria-label={isMobileNavOpen ? 'Close navigation' : 'Open navigation'}
            aria-expanded={isMobileNavOpen}
            aria-controls="dashboard-sidebar"
            onClick={() => setIsMobileNavOpen((isOpen) => !isOpen)}
          >
            Menu
          </button>
          <div className="dashboard-topbar__heading">
            <p className="eyebrow">StockFlow workspace</p>
            <h1>{pageTitle}</h1>
          </div>
          <div className="dashboard-topbar__account">
            <span className="dashboard-topbar__name">{user?.name ?? 'Account'}</span>
            <button
              className="button button--secondary"
              type="button"
              onClick={() => void handleLogout()}
              disabled={isLoggingOut}
            >
              {isLoggingOut ? 'Signing out...' : 'Sign out'}
            </button>
          </div>
        </header>

        {logoutError && (
          <p className="dashboard-logout-error" role="alert">
            {logoutError}
          </p>
        )}

        <nav className="dashboard-breadcrumb" aria-label="Breadcrumb">
          <ol>
            <li>
              {location.pathname !== '/' ? (
                <Link to="/">Home</Link>
              ) : (
                <span aria-current="page">Home</span>
              )}
            </li>
            {isCategoriesPage && (
              <li>
                <span aria-current="page">Categories</span>
              </li>
            )}
            {isProductsPage && (
              <li>
                {isProductListPage ? (
                  <span aria-current="page">Products</span>
                ) : (
                  <Link to="/products">Products</Link>
                )}
              </li>
            )}
            {isProductCreatePage && (
              <li>
                <span aria-current="page">Create Product</span>
              </li>
            )}
            {isProductEditPage && (
              <li>
                <span aria-current="page">Edit Product</span>
              </li>
            )}
            {isProductPricingPage && (
              <li>
                <span aria-current="page">Pricing</span>
              </li>
            )}
            {isProductDetailPage && (
              <li>
                <span aria-current="page">Product Details</span>
              </li>
            )}
            {isInventoryPage && (
              <li>
                {isInventoryListPage ? (
                  <span aria-current="page">Inventory</span>
                ) : (
                  <Link to="/inventory">Inventory</Link>
                )}
              </li>
            )}
            {isInventoryTxPage && (
              <li>
                <span aria-current="page">Transactions</span>
              </li>
            )}
            {isInventoryDetailPage && (
              <li>
                <span aria-current="page">Inventory Details</span>
              </li>
            )}
            {(isOrdersPage || isStaffFulfilmentPage) && (
              <li>
                {isOrderListPage ? (
                  <span aria-current="page">Orders</span>
                ) : (
                  <Link to="/orders">Orders</Link>
                )}
              </li>
            )}
            {isOrderDetailPage && (
              <li>
                <span aria-current="page">Order Details</span>
              </li>
            )}
            {isStaffFulfilmentPage && (
              <li>
                <span aria-current="page">Fulfilment</span>
              </li>
            )}
            {isAccountPage && (
              <li>
                <span aria-current="page">Account &amp; Addresses</span>
              </li>
            )}
            {isCartPage && (
              <li>
                <span aria-current="page">Cart</span>
              </li>
            )}
            {isCheckoutPage && (
              <li>
                <span aria-current="page">Checkout</span>
              </li>
            )}
            {isUnauthorizedPage && (
              <li>
                <span aria-current="page">Access denied</span>
              </li>
            )}
          </ol>
        </nav>

        <main className="dashboard-content">
          {children ?? <Outlet />}
        </main>
      </div>
    </div>
  );
}

export default AppLayout;
