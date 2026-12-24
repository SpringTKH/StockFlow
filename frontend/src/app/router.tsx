import { matchPath, Route, Routes, useLocation } from 'react-router-dom';
import AppLayout from '../components/layouts/AppLayout';
import { useAuth } from './useAuth';
import {
  CUSTOMER_ROUTE_ROLES,
  INVENTORY_ROUTE_ROLES,
  ORDER_ROUTE_ROLES,
  PRODUCT_ROUTE_ROLES,
} from './authorization';
import AuthStatusView from './AuthStatusView';
import ProtectedRoute from './ProtectedRoute';
import HomePage from '../pages/HomePage';
import LoginPage from '../pages/LoginPage';
import RegisterPage from '../pages/RegisterPage';
import NotFoundPage from '../pages/NotFoundPage';
import UnauthorizedPage from '../pages/UnauthorizedPage';
import CategoriesPage from '../pages/CategoriesPage';
import ProductListPage from '../pages/ProductListPage';
import ProductDetailPage from '../pages/ProductDetailPage';
import {
  ProductCreatePage,
  ProductEditPage,
} from '../pages/ProductFormPage';
import ProductPricingPage from '../pages/ProductPricingPage';
import InventoryListPage from '../pages/InventoryListPage';
import InventoryDetailPage from '../pages/InventoryDetailPage';
import InventoryTransactionsPage from '../pages/InventoryTransactionsPage';
import OrderListPage from '../pages/OrderListPage';
import OrderDetailPage from '../pages/OrderDetailPage';
import StaffOrderFulfilmentPage from '../pages/StaffOrderFulfilmentPage';
import CustomerAccountPage from '../pages/CustomerAccountPage';
import CartPage from '../pages/CartPage';
import CheckoutPage from '../pages/CheckoutPage';

function AppRouter() {
  const { status } = useAuth();
  const { pathname } = useLocation();
  const isPublicProductPage = Boolean(
    matchPath('/products', pathname) ||
    (matchPath('/products/:productId', pathname) && !matchPath('/products/create', pathname)),
  );

  if (status === 'loading' && !isPublicProductPage) {
    return <AuthStatusView />;
  }

  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/register" element={<RegisterPage />} />
      <Route path="/products" element={<ProductListPage />} />
      <Route path="/products/:productId" element={<ProductDetailPage />} />
      <Route
        element={
          <ProtectedRoute allowedRoles={PRODUCT_ROUTE_ROLES.manage}>
            <AppLayout />
          </ProtectedRoute>
        }
      >
        <Route path="products/create" element={<ProductCreatePage />} />
        <Route path="products/:productId/edit" element={<ProductEditPage />} />
      </Route>
      <Route
        element={
          <ProtectedRoute allowedRoles={PRODUCT_ROUTE_ROLES.internalView}>
            <AppLayout />
          </ProtectedRoute>
        }
      >
        <Route
          path="products/:productId/prices"
          element={<ProductPricingPage />}
        />
      </Route>
      <Route
        element={
          <ProtectedRoute allowedRoles={INVENTORY_ROUTE_ROLES.view}>
            <AppLayout />
          </ProtectedRoute>
        }
      >
        <Route path="inventory" element={<InventoryListPage />} />
        <Route
          path="inventory/transactions"
          element={<InventoryTransactionsPage />}
        />
        <Route path="inventory/:productId" element={<InventoryDetailPage />} />
      </Route>
      <Route
        element={
          <ProtectedRoute allowedRoles={ORDER_ROUTE_ROLES.view}>
            <AppLayout />
          </ProtectedRoute>
        }
      >
        <Route path="orders" element={<OrderListPage />} />
        <Route path="orders/:orderId" element={<OrderDetailPage />} />
      </Route>
      <Route
        element={
          <ProtectedRoute allowedRoles={ORDER_ROUTE_ROLES.staffFulfilment}>
            <AppLayout />
          </ProtectedRoute>
        }
      >
        <Route
          path="staff/orders/:orderId/fulfilment"
          element={<StaffOrderFulfilmentPage />}
        />
      </Route>
      <Route
        element={
          <ProtectedRoute allowedRoles={CUSTOMER_ROUTE_ROLES.commerce}>
            <AppLayout />
          </ProtectedRoute>
        }
      >
        <Route path="account" element={<CustomerAccountPage />} />
        <Route path="cart" element={<CartPage />} />
        <Route path="checkout" element={<CheckoutPage />} />
      </Route>
      <Route element={<ProtectedRoute><AppLayout /></ProtectedRoute>}>
        <Route index element={<HomePage />} />
        <Route path="categories" element={<CategoriesPage />} />
        <Route path="unauthorized" element={<UnauthorizedPage />} />
      </Route>
      <Route path="*" element={<NotFoundPage />} />
    </Routes>
  );
}

export default AppRouter;
