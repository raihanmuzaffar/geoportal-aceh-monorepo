import { useEffect, type ReactNode } from 'react';
import {
  BrowserRouter,
  Routes,
  Route,
  Navigate,
} from 'react-router-dom';

import Login from './pages/Login';
import Dashboard from './pages/Dashboard';
import DashboardLayout from './components/layout/DashboardLayout';
import PublicLayout from './components/layout/PublicLayout';
import ErrorBoundary from './components/ui/ErrorBoundary';

import AnalyticsIndexPage from './pages/public/AnalyticsIndexPage';
import AnalyticsKependudukanPage from './pages/public/AnalyticsKependudukanPage';
import DataCatalogPage from './pages/public/DataCatalogPage';
import DatasetDetailPage from './pages/public/DatasetDetailPage';
import DomainStatusPage from './pages/public/DomainStatusPage';
import HomePage from './pages/public/HomePage';
import ServiceCatalogPage from './pages/public/ServiceCatalogPage';
import WebGisPage from './pages/public/WebGisPage';

import { useAuthStore } from './store/authStore';
import { normalizeRole, type UserRole } from './utils/rbac';
import Forbidden403Page from './pages/Forbidden403Page';

import PetaniPage from './pages/domain/PetaniPage';
import KependudukanPage from './pages/domain/KependudukanPage';
import KesehatanPage from './pages/domain/KesehatanPage';
import PendidikanPage from './pages/domain/PendidikanPage';
import PertanianPage from './pages/domain/PertanianPage';
import KebencanaanPage from './pages/domain/KebencanaanPage';
import InstansiPage from './pages/domain/InstansiPage';
import MetrikTahunanPage from './pages/domain/MetrikTahunanPage';
import IndividuPage from './pages/domain/IndividuPage';
import KeluargaPage from './pages/domain/KeluargaPage';
import RumahPage from './pages/domain/RumahPage';
import AsetKeluargaPage from './pages/domain/AsetKeluargaPage';
import BantuanSosialPage from './pages/domain/BantuanSosialPage';
import StatistikSosialPage from './pages/domain/StatistikSosialPage';
import MlManagementPage from './pages/MlManagementPage';
import AccountPage from './pages/AccountPage';

function AuthLoading() {
  return (
    <div className="min-h-screen flex items-center justify-center bg-slate-50 text-sm text-slate-600">
      Memeriksa sesi pengguna...
    </div>
  );
}

function ProtectedRoute({
  children,
  allowedRoles,
}: {
  children: ReactNode;
  allowedRoles?: UserRole[];
}) {
  const token = useAuthStore((state) => state.token);
  const user = useAuthStore((state) => state.user);
  const isInitializing = useAuthStore(
    (state) => state.isInitializing,
  );

  if (isInitializing) return <AuthLoading />;

  if (!token) {
    return <Navigate to="/login" replace />;
  }

  // Cek apakah pengguna memiliki role yang diizinkan (Route Guard RBAC)
  if (allowedRoles && allowedRoles.length > 0) {
    const userRole = normalizeRole(user?.role);
    if (!allowedRoles.includes(userRole)) {
      return (
        <Forbidden403Page
          requiredRole={allowedRoles.join(' / ')}
          message={`Halaman ini memerlukan hak akses [${allowedRoles.join(', ')}]. Peran akun Anda saat ini adalah [${userRole}].`}
        />
      );
    }
  }

  return <>{children}</>;
}

function GuestRoute() {
  const token = useAuthStore((state) => state.token);
  const user = useAuthStore((state) => state.user);
  const isInitializing = useAuthStore(
    (state) => state.isInitializing,
  );

  if (isInitializing) return <AuthLoading />;

  if (!token) {
    return <Login />;
  }

  const role = normalizeRole(user?.role);
  return <Navigate to={role === 'user' ? '/' : '/dashboard'} replace />;
}

export default function App() {
  const initialize = useAuthStore(
    (state) => state.initialize,
  );

  useEffect(() => {
    void initialize();
  }, [initialize]);

  return (
    <BrowserRouter>
      <Routes>
        <Route
          path="/login"
          element={
            <ErrorBoundary variant="page" resetKey="/login">
              <GuestRoute />
            </ErrorBoundary>
          }
        />

        <Route element={<PublicLayout />}>
          <Route index element={<HomePage />} />
          <Route path="webgis" element={<WebGisPage />} />
          <Route path="layanan" element={<ServiceCatalogPage />} />
          <Route path="data" element={<DataCatalogPage />} />
          <Route path="data/:slug" element={<DatasetDetailPage />} />

          <Route
            path="analitik"
            element={<AnalyticsIndexPage />}
          />

          <Route
            path="analitik/kependudukan"
            element={<AnalyticsKependudukanPage />}
          />

          <Route
            path="analitik/kesehatan"
            element={<DomainStatusPage slug="kesehatan" />}
          />

          <Route
            path="analitik/pendidikan"
            element={<DomainStatusPage slug="pendidikan" />}
          />

          <Route
            path="analitik/pertanian"
            element={<DomainStatusPage slug="pertanian" />}
          />

          <Route
            path="analitik/kebencanaan"
            element={<DomainStatusPage slug="kebencanaan" />}
          />
        </Route>

        <Route
          element={
            <ProtectedRoute>
              <DashboardLayout />
            </ProtectedRoute>
          }
        >
          <Route
            path="dashboard"
            element={
              <ProtectedRoute allowedRoles={['admin', 'admin_ml', 'operator', 'analis']}>
                <Dashboard />
              </ProtectedRoute>
            }
          />
          <Route path="kependudukan" element={<KependudukanPage />} />
          <Route path="kesehatan" element={<KesehatanPage />} />
          <Route path="pendidikan" element={<PendidikanPage />} />
          <Route path="pertanian" element={<PertanianPage />} />
          <Route
            path="data-petani"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator', 'analis']}>
                <PetaniPage />
              </ProtectedRoute>
            }
          />
          <Route path="kebencanaan" element={<KebencanaanPage />} />
          <Route path="metrik-tahunan" element={<MetrikTahunanPage />} />
          <Route
            path="individu"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator']}>
                <IndividuPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="keluarga"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator']}>
                <KeluargaPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="rumah"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator']}>
                <RumahPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="aset-keluarga"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator']}>
                <AsetKeluargaPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="bantuan-sosial"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator']}>
                <BantuanSosialPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="statistik-sosial"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator', 'analis', 'admin_ml']}>
                <StatistikSosialPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="instansi"
            element={
              <ProtectedRoute allowedRoles={['admin', 'operator', 'analis', 'user']}>
                <InstansiPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="admin/ml"
            element={
              <ProtectedRoute allowedRoles={['admin_ml']}>
                <MlManagementPage />
              </ProtectedRoute>
            }
          />
          <Route
            path="admin/ml/:section"
            element={
              <ProtectedRoute allowedRoles={['admin_ml']}>
                <MlManagementPage />
              </ProtectedRoute>
            }
          />
          <Route path="ml" element={<Navigate to="/admin/ml" replace />} />
          <Route path="akun" element={<AccountPage />} />
          <Route path="403" element={<Forbidden403Page />} />
        </Route>

        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </BrowserRouter>
  );
}
