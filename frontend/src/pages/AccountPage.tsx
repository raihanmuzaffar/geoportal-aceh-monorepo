import { useEffect, useState } from 'react';
import {
  Activity,
  CheckCircle2,
  KeyRound,
  Loader2,
  Save,
  UserRound,
} from 'lucide-react';
import accountService, { type AccountActivityItem } from '../services/accountService';
import { useAuthStore } from '../store/authStore';
import { useRBAC } from '../utils/rbac';
import {
  extractLaravelValidationErrors,
  sanitizeErrorMessage,
} from '../utils/formatters';
import { DashboardStyles, Pager, Panel } from '../components/ui/DashboardKit';
import { FIELD, LABEL } from '../components/ui/dashboardKitUtils';
import FormFieldError from '../components/ui/FormFieldError';
import ErrorState from '../components/ui/ErrorState';
import LatestPublishedMl from '../components/analytics/LatestPublishedMl';

const emptyMeta = { current_page: 1, per_page: 10, total: 0, last_page: 1 };

function formatDate(value: string | null): string {
  if (!value) return 'Waktu tidak tersedia';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return 'Waktu tidak tersedia';

  return date.toLocaleString('id-ID', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function entityLabel(type: string): string {
  const name = type.split('\\').pop() ?? type;
  return name.replace(/([a-z])([A-Z])/g, '$1 $2');
}

function ActivityRow({ item }: { item: AccountActivityItem }) {
  return (
    <li className="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-start sm:justify-between">
      <div className="min-w-0">
        <p className="text-sm font-medium text-neutral-900">{item.action || 'Aktivitas'}</p>
        <p className="mt-0.5 text-xs text-neutral-500">
          {entityLabel(item.auditable_type)}
          {item.auditable_id != null ? ` #${item.auditable_id}` : ''}
        </p>
      </div>
      <time className="shrink-0 text-xs text-neutral-500 sm:pl-4" dateTime={item.created_at ?? undefined}>
        {formatDate(item.created_at)}
      </time>
    </li>
  );
}

export default function AccountPage() {
  const user = useAuthStore((state) => state.user);
  const { badge, role } = useRBAC();

  const [profile, setProfile] = useState({ name: '', email: '' });
  const [profileErrors, setProfileErrors] = useState<Record<string, string[]>>({});
  const [profileMessage, setProfileMessage] = useState('');
  const [profileError, setProfileError] = useState('');
  const [profileSaving, setProfileSaving] = useState(false);

  const [passwords, setPasswords] = useState({
    current_password: '',
    password: '',
    password_confirmation: '',
  });
  const [passwordErrors, setPasswordErrors] = useState<Record<string, string[]>>({});
  const [passwordMessage, setPasswordMessage] = useState('');
  const [passwordError, setPasswordError] = useState('');
  const [passwordSaving, setPasswordSaving] = useState(false);

  const [activity, setActivity] = useState<AccountActivityItem[]>([]);
  const [meta, setMeta] = useState(emptyMeta);
  const [activityPage, setActivityPage] = useState(1);
  const [activityLoading, setActivityLoading] = useState(true);
  const [activityError, setActivityError] = useState('');
  const [activityReload, setActivityReload] = useState(0);

  useEffect(() => {
    if (!user) return;
    setProfile({ name: user.name ?? '', email: user.email ?? '' });
  }, [user]);

  useEffect(() => {
    let active = true;
    setActivityLoading(true);
    setActivityError('');

    accountService
      .getActivity(activityPage)
      .then((result) => {
        if (!active) return;
        setActivity(result.items);
        setMeta(result.meta);
      })
      .catch((error: unknown) => {
        if (!active) return;
        setActivityError(sanitizeErrorMessage(error, 'Gagal memuat aktivitas akun'));
      })
      .finally(() => {
        if (active) setActivityLoading(false);
      });

    return () => {
      active = false;
    };
  }, [activityPage, activityReload]);

  const handleProfileSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (profileSaving) return;
    setProfileErrors({});
    setProfileError('');
    setProfileMessage('');
    setProfileSaving(true);

    try {
      const updated = await accountService.updateProfile({
        name: profile.name.trim(),
        email: profile.email.trim(),
      });

      const current = useAuthStore.getState().user;
      if (current) {
        useAuthStore.setState({ user: { ...current, ...updated } });
      }

      setProfileMessage('Profil berhasil disimpan.');
    } catch (error: unknown) {
      const validation = extractLaravelValidationErrors(error);
      setProfileErrors(validation);
      if (Object.keys(validation).length === 0) {
        setProfileError(sanitizeErrorMessage(error, 'Gagal menyimpan profil'));
      }
    } finally {
      setProfileSaving(false);
    }
  };

  const handlePasswordSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (passwordSaving) return;
    setPasswordErrors({});
    setPasswordError('');
    setPasswordMessage('');

    const localErrors: Record<string, string[]> = {};
    if (!passwords.current_password) {
      localErrors.current_password = ['Password saat ini wajib diisi.'];
    }
    if (passwords.password.length < 8) {
      localErrors.password = ['Password baru minimal 8 karakter.'];
    }
    if (passwords.password !== passwords.password_confirmation) {
      localErrors.password_confirmation = ['Konfirmasi password tidak cocok.'];
    }

    if (Object.keys(localErrors).length > 0) {
      setPasswordErrors(localErrors);
      return;
    }

    setPasswordSaving(true);

    try {
      await accountService.updatePassword(passwords);
      setPasswords({ current_password: '', password: '', password_confirmation: '' });
      setPasswordMessage('Password diperbarui. Sesi lain telah dikeluarkan.');
    } catch (error: unknown) {
      const validation = extractLaravelValidationErrors(error);
      setPasswordErrors(validation);
      if (Object.keys(validation).length === 0) {
        setPasswordError(sanitizeErrorMessage(error, 'Gagal memperbarui password'));
      }
    } finally {
      setPasswordSaving(false);
    }
  };

  return (
    <div className="mx-auto max-w-5xl space-y-5">
      <DashboardStyles />

      <header className="pd-up flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="pd-m text-[11px] uppercase tracking-wider text-neutral-500">Pengaturan akun</p>
          <h1 className="mt-1 text-[26px] font-medium tracking-tight text-neutral-900">Akun Saya</h1>
        </div>
        <span className={`inline-flex w-fit items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium ${badge.badgeClass}`}>
          {badge.label}
        </span>
      </header>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel title="Profil">
          <form onSubmit={handleProfileSubmit} className="space-y-4 p-4">
            <div>
              <label htmlFor="account-name" className={LABEL}>Nama lengkap</label>
              <input
                id="account-name"
                className={FIELD}
                value={profile.name}
                onChange={(event) => setProfile((prev) => ({ ...prev, name: event.target.value }))}
                autoComplete="name"
                required
                aria-invalid={Boolean(profileErrors.name)}
              />
              <FormFieldError errors={profileErrors.name} />
            </div>

            <div>
              <label htmlFor="account-email" className={LABEL}>Email</label>
              <input
                id="account-email"
                type="email"
                className={FIELD}
                value={profile.email}
                onChange={(event) => setProfile((prev) => ({ ...prev, email: event.target.value }))}
                autoComplete="email"
                required
                aria-invalid={Boolean(profileErrors.email)}
              />
              <FormFieldError errors={profileErrors.email} />
            </div>

            <div>
              <p className="text-xs text-neutral-500">Peran</p>
              <p className="mt-1 flex items-center gap-1.5 text-sm text-neutral-800">
                <UserRound className="h-4 w-4 text-neutral-400" aria-hidden="true" />
                {badge.label} · {badge.description}
              </p>
            </div>

            {profileMessage ? (
              <p role="status" className="flex items-center gap-1.5 text-sm text-emerald-700">
                <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                {profileMessage}
              </p>
            ) : null}
            {profileError ? <p role="alert" className="text-sm text-rose-600">{profileError}</p> : null}

            <button type="submit" disabled={profileSaving} className="inline-flex h-10 items-center gap-2 rounded-lg bg-neutral-900 px-4 text-sm font-medium text-white transition-colors hover:bg-neutral-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900 disabled:opacity-60">
              {profileSaving ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <Save className="h-4 w-4" aria-hidden="true" />}
              {profileSaving ? 'Menyimpan...' : 'Simpan profil'}
            </button>
          </form>
        </Panel>

        <Panel title="Keamanan akun">
          <form onSubmit={handlePasswordSubmit} className="space-y-4 p-4">
            <div>
              <label htmlFor="account-current-password" className={LABEL}>Password saat ini</label>
              <input
                id="account-current-password"
                type="password"
                className={FIELD}
                value={passwords.current_password}
                onChange={(event) => setPasswords((prev) => ({ ...prev, current_password: event.target.value }))}
                autoComplete="current-password"
                required
                aria-invalid={Boolean(passwordErrors.current_password)}
              />
              <FormFieldError errors={passwordErrors.current_password} />
            </div>

            <div>
              <label htmlFor="account-new-password" className={LABEL}>Password baru</label>
              <input
                id="account-new-password"
                type="password"
                className={FIELD}
                value={passwords.password}
                onChange={(event) => setPasswords((prev) => ({ ...prev, password: event.target.value }))}
                autoComplete="new-password"
                minLength={8}
                required
                aria-invalid={Boolean(passwordErrors.password)}
              />
              <FormFieldError errors={passwordErrors.password} />
            </div>

            <div>
              <label htmlFor="account-confirm-password" className={LABEL}>Ulangi password baru</label>
              <input
                id="account-confirm-password"
                type="password"
                className={FIELD}
                value={passwords.password_confirmation}
                onChange={(event) => setPasswords((prev) => ({ ...prev, password_confirmation: event.target.value }))}
                autoComplete="new-password"
                required
                aria-invalid={Boolean(passwordErrors.password_confirmation)}
              />
              <FormFieldError errors={passwordErrors.password_confirmation} />
            </div>

            <p className="flex items-center gap-1.5 text-xs text-neutral-500">
              <KeyRound className="h-4 w-4 text-neutral-400" aria-hidden="true" />
              Mengubah password akan mengeluarkan sesi login lain.
            </p>

            {passwordMessage ? (
              <p role="status" className="flex items-center gap-1.5 text-sm text-emerald-700">
                <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                {passwordMessage}
              </p>
            ) : null}
            {passwordError ? <p role="alert" className="text-sm text-rose-600">{passwordError}</p> : null}

            <button type="submit" disabled={passwordSaving} className="inline-flex h-10 items-center gap-2 rounded-lg border border-neutral-300 bg-white px-4 text-sm font-medium text-neutral-800 transition-colors hover:bg-neutral-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900 disabled:opacity-60">
              {passwordSaving ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : <KeyRound className="h-4 w-4" aria-hidden="true" />}
              {passwordSaving ? 'Memperbarui...' : 'Ubah password'}
            </button>
          </form>
        </Panel>
      </div>

      <LatestPublishedMl title="Ringkasan hasil ML terpublikasi" limit={3} />

      <Panel
        title="Aktivitas akun"
        right={<span className="text-xs text-neutral-500">{meta.total} catatan</span>}
        delay={120}
      >
        {activityLoading ? (
          <div className="space-y-2 p-4" aria-busy="true" aria-label="Memuat aktivitas akun">
            {[0, 1, 2].map((row) => (
              <div key={row} className="h-10 animate-pulse rounded-lg bg-neutral-100" />
            ))}
          </div>
        ) : activityError ? (
          <div className="p-4">
            <ErrorState
              message={activityError}
              onRetry={() => setActivityReload((current) => current + 1)}
              isRetrying={activityLoading}
            />
          </div>
        ) : activity.length === 0 ? (
          <div className="flex flex-col items-center gap-2 px-4 py-10 text-center">
            <Activity className="h-6 w-6 text-neutral-300" aria-hidden="true" />
            <p className="text-sm font-medium text-neutral-700">Belum ada aktivitas tercatat</p>
            <p className="max-w-sm text-xs text-neutral-500">
              Perubahan profil, password, dan tindakan lain yang tercatat pada akun {role} akan muncul di sini.
            </p>
          </div>
        ) : (
          <>
            <ul className="divide-y divide-neutral-100">
              {activity.map((item) => <ActivityRow key={item.id} item={item} />)}
            </ul>
            <Pager
              page={meta.current_page}
              pages={Math.max(1, meta.last_page)}
              total={meta.total}
              noun="aktivitas"
              onChange={setActivityPage}
            />
          </>
        )}
      </Panel>
    </div>
  );
}
