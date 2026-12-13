import { useEffect, useId, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import {
  AlertTriangle,
  BarChart3,
  Briefcase,
  Building2,
  ChevronsUpDown,
  Globe,
  GraduationCap,
  HeartPulse,
  Home,
  LayoutDashboard,
  LogOut,
  Map,
  Menu,
  PieChart,
  Search,
  ShieldCheck,
  Sprout,
  UserCheck,
  Users,
  X,
  Cpu,
  type LucideIcon,
} from 'lucide-react';
import { IS_DEMO_MODE } from '../../config/appMode';
import { useAuthStore } from '../../store/authStore';
import { useRBAC, type AppResource } from '../../utils/rbac';
import ErrorBoundary from '../ui/ErrorBoundary';

type NavItem = { to: string; label: string; icon: LucideIcon; adminOnly?: boolean; resource?: AppResource };

const navGroups: { label: string; items: NavItem[] }[] = [
  {
    label: 'Menu utama',
    items: [
      { to: '/dashboard', label: 'Ringkasan', icon: LayoutDashboard, resource: 'dashboard' },
      { to: '/akun', label: 'Akun Saya', icon: UserCheck },
      { to: '/', label: 'Portal publik', icon: Globe },
    ],
  },
  {
    label: 'Data',
    items: [
      { to: '/kependudukan', label: 'Kependudukan', icon: Users },
      { to: '/kesehatan', label: 'Kesehatan', icon: HeartPulse },
      { to: '/pendidikan', label: 'Pendidikan', icon: GraduationCap },
      { to: '/pertanian', label: 'Pertanian', icon: Sprout },
      { to: '/data-petani', label: 'Data Petani', icon: UserCheck, resource: 'petani' },
      { to: '/kebencanaan', label: 'Kebencanaan', icon: AlertTriangle },
      { to: '/metrik-tahunan', label: 'Metrik Tahunan', icon: BarChart3, resource: 'annual_metrics' },
    ],
  },
  {
    label: 'Sosial & Keluarga',
    items: [
      { to: '/individu', label: 'Individu', icon: UserCheck, resource: 'individu' },
      { to: '/keluarga', label: 'Keluarga', icon: Users, resource: 'keluarga' },
      { to: '/rumah', label: 'Rumah & Hunian', icon: Home, resource: 'rumah' },
      { to: '/aset-keluarga', label: 'Aset Keluarga', icon: Briefcase, resource: 'aset_keluarga' },
      { to: '/bantuan-sosial', label: 'Bantuan Sosial', icon: ShieldCheck, resource: 'bantuan_sosial' },
      { to: '/statistik-sosial', label: 'Statistik Sosial', icon: PieChart, resource: 'statistik_sosial' },
    ],
  },
  {
    label: 'Tata Kelola',
    items: [
      { to: '/instansi', label: 'Instansi & Anggota', icon: Building2, resource: 'instansi' },
    ],
  },
  {
    label: 'ML',
    items: [
      { to: '/admin/ml', label: 'Admin ML', icon: Cpu, adminOnly: true },
    ],
  },
];

const pageTitles: Record<string, string> = {
  '/dashboard': 'Ringkasan',
  '/akun': 'Akun Saya',
  '/kependudukan': 'Kependudukan',
  '/kesehatan': 'Kesehatan',
  '/pendidikan': 'Pendidikan',
  '/pertanian': 'Pertanian',
  '/data-petani': 'Data Petani',
  '/kebencanaan': 'Kebencanaan',
  '/metrik-tahunan': 'Metrik Sektoral Tahunan',
  '/individu': 'Data Individu',
  '/keluarga': 'Keluarga & Anggota',
  '/rumah': 'Rumah & Hunian',
  '/aset-keluarga': 'Aset Keluarga',
  '/bantuan-sosial': 'Bantuan Sosial',
  '/statistik-sosial': 'Statistik Sosial Anonim',
  '/instansi': 'Instansi & Anggota',
  '/403': 'Akses ditolak',
  '/admin/ml': 'ML Operations Center',
  '/admin/ml/overview': 'ML Operations Center · Overview',
  '/admin/ml/sectors': 'ML Operations Center · Sectors & Models',
  '/admin/ml/datasets': 'ML Operations Center · Datasets',
  '/admin/ml/training': 'ML Operations Center · Training Center',
  '/admin/ml/evaluation': 'ML Operations Center · Evaluation',
  '/admin/ml/models': 'ML Operations Center · Model Registry',
  '/admin/ml/registry': 'ML Operations Center · Model Registry',
  '/admin/ml/approvals': 'ML Operations Center · Approvals & Publication',
  '/admin/ml/audit': 'ML Operations Center · Activity & Audit',
  '/ml': 'ML Operations Center',
};

function SidebarNav({ onNavigate }: { onNavigate?: () => void }) {
  const baseId = useId();
  const { isAdminMl, can } = useRBAC();

  const visibleGroups = useMemo(
    () =>
      navGroups
        .map((group) => ({
          ...group,
          items: group.items.filter(
            (item) => (!item.adminOnly || isAdminMl) && (!item.resource || can('view', item.resource)),
          ),
        }))
        .filter((group) => group.items.length > 0),
    [isAdminMl, can],
  );

  return (
    <nav aria-label="Navigasi utama dashboard" className="app-nav">
      {visibleGroups.map((group, index) => {
        const headingId = `${baseId}-group-${index}`;
        return (
          <div key={group.label} role="group" aria-labelledby={headingId} className="app-nav-group">
            <p id={headingId} className="app-nav-heading">{group.label}</p>
            <ul className="app-nav-list">
              {group.items.map((item) => {
                const Icon = item.icon;
                return (
                  <li key={item.to}>
                    <NavLink
                      to={item.to}
                      end={item.to !== '/admin/ml'}
                      onClick={onNavigate}
                      className="app-nav-link"
                      title={item.label}
                    >
                      <Icon className="app-nav-icon" aria-hidden="true" />
                      <span className="app-nav-label">{item.label}</span>
                    </NavLink>
                  </li>
                );
              })}
            </ul>
          </div>
        );
      })}
    </nav>
  );
}

function ProfileMenu({ variant, onLogout }: { variant: 'sidebar' | 'topbar'; onLogout: () => void }) {
  const [open, setOpen] = useState(false);
  const rootRef = useRef<HTMLDivElement>(null);
  const buttonRef = useRef<HTMLButtonElement>(null);
  const menuId = useId();
  const { user, badge, can } = useRBAC();
  const location = useLocation();

  const name = user?.name ?? 'Pengguna';
  const initial = user?.name?.trim().charAt(0).toUpperCase() || 'P';

  useEffect(() => {
    setOpen(false);
  }, [location.pathname]);

  useEffect(() => {
    if (!open) return;

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setOpen(false);
        buttonRef.current?.focus();
      }
    };
    const handlePointerDown = (event: MouseEvent) => {
      if (!rootRef.current?.contains(event.target as Node)) setOpen(false);
    };

    document.addEventListener('keydown', handleKeyDown);
    document.addEventListener('mousedown', handlePointerDown);
    return () => {
      document.removeEventListener('keydown', handleKeyDown);
      document.removeEventListener('mousedown', handlePointerDown);
    };
  }, [open]);

  return (
    <div ref={rootRef} className="app-profile" data-variant={variant}>
      <button
        ref={buttonRef}
        type="button"
        onClick={() => setOpen((previous) => !previous)}
        aria-expanded={open}
        aria-controls={open ? menuId : undefined}
        aria-label={`Menu akun, ${name}`}
        className="app-profile-trigger"
      >
        <span className="app-avatar" aria-hidden="true">{initial}</span>
        {variant === 'sidebar' ? (
          <>
            <span className="app-profile-copy">
              <span className="app-profile-name">{name}</span>
              <span className="app-profile-role">{badge.label}</span>
            </span>
            <ChevronsUpDown className="app-profile-chevron" aria-hidden="true" />
          </>
        ) : null}
      </button>

      {open ? (
        <div id={menuId} className="app-profile-menu">
          <p className="app-menu-name">{name}</p>
          <p className="app-menu-email">{user?.email ?? 'Email tidak tersedia'}</p>
          <p className="app-menu-role">
            Peran {badge.label}. {can('create') ? 'Dapat mengelola data.' : 'Akses hanya baca.'}
          </p>
          <Link to="/akun" className="app-menu-action">Akun saya</Link>
          <Link to="/" className="app-menu-action">Kembali ke portal publik</Link>
          <button type="button" onClick={onLogout} className="app-menu-action" data-tone="danger">
            <LogOut aria-hidden="true" />
            Keluar
          </button>
        </div>
      ) : null}
    </div>
  );
}

export default function DashboardLayout() {
  const [mobileNavOpen, setMobileNavOpen] = useState(false);
  const mobileNavRef = useRef<HTMLDivElement>(null);
  const mobileButtonRef = useRef<HTMLButtonElement>(null);
  const searchRef = useRef<HTMLInputElement>(null);

  const logout = useAuthStore((state) => state.logout);
  const { isUser } = useRBAC();
  const homePath = isUser ? '/' : '/dashboard';
  const location = useLocation();
  const navigate = useNavigate();

  const pageTitle = pageTitles[location.pathname] ?? 'Dashboard';
  const isDashboard = location.pathname === '/dashboard';

  const shortcutLabel = useMemo(
    () => (typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘ K' : 'Ctrl K'),
    [],
  );

  const handleLogout = async () => {
    try {
      await logout();
    } catch {
      localStorage.removeItem('token');
      localStorage.removeItem('geoportal-demo-session');
    } finally {
      navigate('/login', { replace: true });
    }
  };

  useEffect(() => {
    setMobileNavOpen(false);
  }, [location.pathname]);

  // Ctrl/⌘ + K memfokuskan kolom cari.
  useEffect(() => {
    const handleShortcut = (event: KeyboardEvent) => {
      if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        searchRef.current?.focus();
        searchRef.current?.select();
      }
    };
    document.addEventListener('keydown', handleShortcut);
    return () => document.removeEventListener('keydown', handleShortcut);
  }, []);

  // Drawer mobile: fokus masuk, Esc menutup, Tab berputar di dalam drawer.
  useEffect(() => {
    if (!mobileNavOpen) return;

    const previousFocus = document.activeElement as HTMLElement | null;
    mobileNavRef.current?.querySelector<HTMLElement>('a[href], button')?.focus();

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setMobileNavOpen(false);
        mobileButtonRef.current?.focus();
        return;
      }
      if (event.key !== 'Tab') return;

      const focusable = mobileNavRef.current?.querySelectorAll<HTMLElement>('a[href], button:not([disabled])');
      if (!focusable || focusable.length === 0) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];

      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    };

    document.addEventListener('keydown', handleKeyDown);
    return () => {
      document.removeEventListener('keydown', handleKeyDown);
      previousFocus?.focus();
    };
  }, [mobileNavOpen]);

  const handleSearch = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const query = searchRef.current?.value.trim() ?? '';
    if (!query) return;

    if (location.pathname === '/dashboard') {
      window.dispatchEvent(new CustomEvent('geoportal:search', { detail: query }));
      return;
    }

    sessionStorage.setItem('geoportal-pending-search', query);
    navigate(homePath);
  };

  return (
    <div className="app-frame dash-scope">
      <a href="#main-content" className="app-skip-link">Lewati ke konten</a>

      <div className="app-card">
        <aside className="app-sidebar">
          <Link to={homePath} className="app-brand" aria-label="Geoportal Aceh, ke ringkasan">
            <span className="app-brand-mark">
              <Map className="app-brand-icon" aria-hidden="true" />
            </span>
            <span className="app-brand-copy">
              <span className="app-brand-sub">Ruang administrasi</span>
              <span className="app-brand-name">Geoportal Aceh</span>
            </span>
          </Link>

          <div className="app-sidebar-scroll">
            <SidebarNav />
          </div>

          <div className="app-sidebar-profile">
            <ProfileMenu variant="sidebar" onLogout={() => void handleLogout()} />
          </div>
        </aside>

        <div className="app-column">
          <header className="app-topbar">
            <button
              ref={mobileButtonRef}
              type="button"
              onClick={() => setMobileNavOpen(true)}
              aria-expanded={mobileNavOpen}
              aria-controls="mobile-navigation"
              aria-label="Buka menu navigasi"
              className="app-mobile-button"
            >
              <Menu className="app-nav-icon" aria-hidden="true" />
            </button>

            <nav aria-label="Breadcrumb" className="app-crumbs">
              <ol>
                <li>Dashboard</li>
                <li aria-current="page">{pageTitle}</li>
              </ol>
            </nav>

            {IS_DEMO_MODE ? <span className="app-demo-tag">Data demo</span> : null}

            <form className="app-search" role="search" onSubmit={handleSearch}>
              <Search className="app-search-icon" aria-hidden="true" />
              <input
                ref={searchRef}
                type="search"
                aria-label="Cari wilayah di dashboard"
                placeholder="Cari wilayah"
              />
              <kbd className="app-search-key" aria-hidden="true">{shortcutLabel}</kbd>
            </form>

            <ProfileMenu variant="topbar" onLogout={() => void handleLogout()} />
          </header>

          <main id="main-content" tabIndex={-1} className="app-main">
            <div key={location.pathname} className="app-route">
              {isDashboard ? (
                <ErrorBoundary
                  variant="page"
                  resetKey={location.pathname}
                  title="Halaman dashboard mengalami kendala"
                >
                  <Outlet />
                </ErrorBoundary>
              ) : (
                <div className="app-subpage">
                  <ErrorBoundary
                    variant="page"
                    resetKey={location.pathname}
                    title="Halaman tidak dapat ditampilkan"
                  >
                    <Outlet />
                  </ErrorBoundary>
                </div>
              )}
            </div>
          </main>
        </div>
      </div>

      {mobileNavOpen ? (
        <div className="app-drawer-layer">
          <button
            type="button"
            tabIndex={-1}
            aria-label="Tutup menu navigasi"
            onClick={() => setMobileNavOpen(false)}
            className="app-drawer-backdrop"
          />
          <div
            ref={mobileNavRef}
            id="mobile-navigation"
            role="dialog"
            aria-modal="true"
            aria-label="Menu navigasi dashboard"
            className="app-drawer"
          >
            <div className="app-drawer-head">
              <div className="app-brand-copy">
                <span className="app-brand-sub">Ruang administrasi</span>
                <span className="app-brand-name">Geoportal Aceh</span>
              </div>
              <button
                type="button"
                onClick={() => {
                  setMobileNavOpen(false);
                  mobileButtonRef.current?.focus();
                }}
                aria-label="Tutup menu"
                className="app-drawer-close"
              >
                <X aria-hidden="true" />
              </button>
            </div>
            <div className="app-sidebar-scroll app-drawer-scroll">
              <SidebarNav onNavigate={() => setMobileNavOpen(false)} />
            </div>
            <button
              type="button"
              onClick={() => {
                setMobileNavOpen(false);
                void handleLogout();
              }}
              className="app-drawer-logout"
            >
              <LogOut aria-hidden="true" />
              Keluar
            </button>
          </div>
        </div>
      ) : null}
    </div>
  );
}