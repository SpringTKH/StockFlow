import { matchPath, Route, Routes, useLocation } from 'react-router-dom';
import AppLayout from '../components/layouts/AppLayout';
import { useAuth } from './useAuth';
import { PRODUCT_ROUTE_ROLES } from './authorization';
import AuthStatusView from './AuthStatusView';
import ProtectedRoute from './ProtectedRoute';
import HomePage from '../pages/HomePage';
import LoginPage from '../pages/LoginPage';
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
