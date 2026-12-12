import { useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { Eye, EyeOff, Loader2 } from 'lucide-react';
import { useAuthStore } from '../store/authStore';
import { normalizeRole } from '../utils/rbac';
import {
  extractLaravelValidationErrors,
  sanitizeErrorMessage,
} from '../utils/formatters';

/* ------------------------------------------------------------------ *
 * IMPORT LOGO & FOTO ANDA DI SINI
 *  1. Taruh file logo   -> src/assets/logo.png        (atau .svg / .webp)
 *  2. Taruh file foto   -> src/assets/login-hero.png  (atau .png / .webp)
 *  Kalau nama/ekstensi file berbeda, ubah dua baris import di bawah.
 * ------------------------------------------------------------------ */
import logoSrc from '../assets/logo.png';
import heroSrc from '../assets/image.png';

const SHOW_SOCIAL = false; // Menonaktifkan tautan sosial placeholder tanpa tujuan nyata

type FieldName = 'email' | 'password';
type FieldErrors = Partial<Record<FieldName, string>>;

function SocialIcons() {
  return (
    <div className="lg-step mt-7 flex justify-center gap-3">
      <a href="#" aria-label="Facebook" className="lg-social">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M14 8V6.5c0-.7.3-1 1-1h2V2h-3c-3 0-4.5 1.8-4.5 4.3V8H7v3.5h2.5V22H14V11.5h2.7L17 8z" /></svg>
      </a>
      <a href="#" aria-label="Instagram" className="lg-social">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="3.5" y="3.5" width="17" height="17" rx="5" /><circle cx="12" cy="12" r="4" /><circle cx="17.2" cy="6.8" r="0.8" fill="currentColor" /></svg>
      </a>
      <a href="#" aria-label="X" className="lg-social">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M18.2 3H21l-6.5 7.4L22 21h-5.9l-4.6-6-5.3 6H3.4l7-8L2 3h6l4.2 5.5zM17.2 19h1.6L7 4.9H5.3z" /></svg>
      </a>
    </div>
  );
}

const styles = `
.lg-root {
  --lg-paper: #F6F9F5;
  --lg-green-900: #12382A;
  --lg-green-700: #1E5B43;
  --lg-green-500: #3A8A63;
  --lg-green-100: #DCEBE0;
  --lg-ink: #15241C;
  --lg-muted: #46534B;
  --lg-line: #CFDCD3;
  --lg-error: #A8321F;
  font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
  color: var(--lg-ink);
  background: var(--lg-paper);
}
.lg-root h1, .lg-root p, .lg-root label, .lg-root input, .lg-root button, .lg-root a {
  font-family: inherit;
}

@keyframes lg-hero-settle {
  from { transform: scale(1.08); }
  to   { transform: scale(1); }
}
@keyframes lg-rise {
  from { opacity: 0; transform: translateY(12px); }
  to   { opacity: 1; transform: translateY(0); }
}
@keyframes lg-fade {
  from { opacity: 0; }
  to   { opacity: 1; }
}
.lg-hero { animation: lg-hero-settle 1.8s cubic-bezier(0.22, 0.61, 0.36, 1) both; }
.lg-hero-logo { opacity: 0; animation: lg-fade 0.8s ease 0.4s forwards; }
.lg-step { opacity: 0; animation: lg-rise 0.65s cubic-bezier(0.22, 0.61, 0.36, 1) forwards; }
.lg-step:nth-child(1) { animation-delay: 0.20s; }
.lg-step:nth-child(2) { animation-delay: 0.30s; }
.lg-step:nth-child(3) { animation-delay: 0.40s; }
.lg-step:nth-child(4) { animation-delay: 0.50s; }
.lg-step:nth-child(5) { animation-delay: 0.60s; }
.lg-step:nth-child(6) { animation-delay: 0.70s; }
.lg-step:nth-child(7) { animation-delay: 0.80s; }
.lg-step:nth-child(8) { animation-delay: 0.90s; }

.lg-label { display: block; margin-bottom: 7px; font-size: 0.8125rem; color: var(--lg-muted); }
.lg-input {
  width: 100%; height: 44px; padding: 0 14px;
  font-size: 0.9375rem; color: var(--lg-ink);
  background: #fff; border: 1px solid var(--lg-line); border-radius: 3px;
  transition: border-color 0.18s ease, box-shadow 0.18s ease;
}
.lg-input::placeholder { color: #9AA99F; }
.lg-input:hover { border-color: #AFC2B5; }
.lg-input:focus { outline: none; border-color: var(--lg-green-700); box-shadow: 0 0 0 3px rgba(58,138,99,0.2); }
.lg-input[aria-invalid='true'] { border-color: var(--lg-error); }
.lg-error { margin-top: 6px; font-size: 0.8125rem; color: var(--lg-error); }

.lg-pw { position: relative; }
.lg-pw .lg-input { padding-right: 44px; }
.lg-pw-toggle {
  position: absolute; top: 0; right: 0; width: 44px; height: 44px;
  display: flex; align-items: center; justify-content: center;
  color: var(--lg-muted); transition: color 0.18s ease;
}
.lg-pw-toggle:hover { color: var(--lg-green-700); }
.lg-pw-toggle:focus-visible { outline: 2px solid var(--lg-green-500); outline-offset: -2px; border-radius: 3px; }

.lg-forgot { display: inline-block; margin-top: 8px; font-size: 0.75rem; color: var(--lg-muted); transition: color 0.18s ease; }
.lg-forgot:hover { color: var(--lg-green-700); text-decoration: underline; }

.lg-button {
  display: flex; align-items: center; justify-content: center; gap: 8px;
  width: 100%; height: 48px;
  font-size: 0.875rem; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase;
  color: #fff; background: var(--lg-green-900); border-radius: 3px;
  transition: background-color 0.2s ease, transform 0.12s ease;
}
.lg-button:hover:not(:disabled) { background: var(--lg-green-700); }
.lg-button:active:not(:disabled) { transform: scale(0.985); }
.lg-button:focus-visible { outline: 2px solid var(--lg-green-500); outline-offset: 3px; }
.lg-button:disabled { opacity: 0.75; cursor: progress; }

.lg-alert { padding: 10px 14px; font-size: 0.875rem; color: var(--lg-error); background: #FBEDEA; border-left: 3px solid var(--lg-error); border-radius: 2px; }

.lg-link { font-size: 0.8125rem; font-weight: 600; color: var(--lg-ink); text-decoration: underline; text-underline-offset: 3px; transition: color 0.18s ease; }
.lg-link:hover { color: var(--lg-green-500); }

.lg-social {
  width: 28px; height: 28px; padding: 6px; border-radius: 9999px;
  color: #fff; background: #A5B2AA; transition: background-color 0.18s ease;
}
.lg-social:hover { background: var(--lg-green-700); }
.lg-social:focus-visible { outline: 2px solid var(--lg-green-500); outline-offset: 2px; }

@media (prefers-reduced-motion: reduce) {
  .lg-hero, .lg-hero-logo, .lg-step { animation: none; opacity: 1; transform: none; }
  .lg-input, .lg-button, .lg-link, .lg-forgot, .lg-pw-toggle, .lg-social { transition: none; }
}
`;

export default function Login() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});
  const [serverError, setServerError] = useState('');
  const [loading, setLoading] = useState(false);

  const emailRef = useRef<HTMLInputElement>(null);
  const passwordRef = useRef<HTMLInputElement>(null);
  const submittingRef = useRef(false);

  const login = useAuthStore((state) => state.login);
  const navigate = useNavigate();

  const validateField = (field: FieldName, value: string): string => {
    if (field === 'email') {
      if (!value.trim()) return 'Email wajib diisi.';
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim())) {
        return 'Masukkan alamat email yang valid.';
      }
      return '';
    }
    if (!value) return 'Kata sandi wajib diisi.';
    return '';
  };

  const handleFieldChange = (field: FieldName, value: string) => {
    if (field === 'email') setEmail(value);
    else setPassword(value);

    setServerError('');
    setFieldErrors((previous) => {
      if (!previous[field]) return previous;
      return { ...previous, [field]: validateField(field, value) };
    });
  };

  const handleFieldBlur = (field: FieldName) => {
    const value = field === 'email' ? email : password;
    setFieldErrors((previous) => ({
      ...previous,
      [field]: validateField(field, value),
    }));
  };

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (submittingRef.current) return;
    setServerError('');

    const nextErrors: FieldErrors = {
      email: validateField('email', email),
      password: validateField('password', password),
    };
    setFieldErrors(nextErrors);

    if (nextErrors.email && emailRef.current) {
      emailRef.current.focus();
      return;
    }
    if (nextErrors.password && passwordRef.current) {
      passwordRef.current.focus();
      return;
    }

    submittingRef.current = true;
    setLoading(true);
    try {
      await login(email.trim(), password);
      const role = normalizeRole(useAuthStore.getState().user?.role);
      navigate(role === 'user' ? '/' : '/dashboard', { replace: true });
    } catch (err: unknown) {
      const validationErrors = extractLaravelValidationErrors(err);
      const mappedErrors: FieldErrors = {};

      if (validationErrors.email?.[0]) mappedErrors.email = validationErrors.email[0];
      if (validationErrors.password?.[0]) mappedErrors.password = validationErrors.password[0];

      if (mappedErrors.email || mappedErrors.password) {
        setFieldErrors((previous) => ({ ...previous, ...mappedErrors }));
        setServerError('Periksa kembali kolom yang ditandai.');
      } else {
        setServerError(
          sanitizeErrorMessage(err, 'Masuk gagal. Periksa email dan kata sandi, lalu coba lagi.'),
        );
      }
    } finally {
      submittingRef.current = false;
      setLoading(false);
    }
  };

  return (
    <div className="lg-root min-h-[100dvh] w-full lg:grid lg:h-[100dvh] lg:grid-cols-2">
      <style>{styles}</style>

      {/* Kiri: foto layar penuh + logo */}
      <aside className="relative hidden overflow-hidden bg-[#DCEBE0] lg:block" aria-hidden="true">
        <img
          src={heroSrc}
          alt=""
          className="lg-hero absolute inset-0 h-full w-full object-cover"
        />
        <div className="lg-hero-logo absolute left-10 top-10 rounded border border-[#D9D4C7] bg-[#F7F4EC] px-4 py-3">
          <img src={logoSrc} alt="" className="h-10 w-auto" />
        </div>
      </aside>

      {/* Kanan: form layar penuh */}
      <main className="flex min-h-[100dvh] items-center justify-center overflow-y-auto px-6 py-12 sm:px-12 lg:min-h-0">
        <div className="w-full max-w-[380px]">
          <div className="flex flex-col">
            <div className="lg-step mb-9 flex justify-center">
              <img src={logoSrc} alt="Logo" className="h-20 w-auto" />
            </div>

            <h1 className="lg-step mb-5 text-[1.25rem] font-bold" style={{ color: 'var(--lg-ink)' }}>
              Selamat datang kembali
            </h1>

            {serverError ? (
              <div role="alert" className="lg-alert mb-4">
                {serverError}
              </div>
            ) : null}

            <form onSubmit={handleSubmit} noValidate className="contents">
              <div className="lg-step mb-4">
                <label htmlFor="email" className="lg-label">Email</label>
                <input
                  ref={emailRef}
                  id="email"
                  type="email"
                  inputMode="email"
                  autoComplete="username"
                  value={email}
                  onChange={(event) => handleFieldChange('email', event.target.value)}
                  onBlur={() => handleFieldBlur('email')}
                  aria-invalid={Boolean(fieldErrors.email)}
                  aria-describedby={fieldErrors.email ? 'email-error' : undefined}
                  placeholder="nama@instansi.go.id"
                  className="lg-input"
                />
                {fieldErrors.email ? <p id="email-error" className="lg-error">{fieldErrors.email}</p> : null}
              </div>

              <div className="lg-step mb-6">
                <label htmlFor="password" className="lg-label">Kata sandi</label>
                <div className="lg-pw">
                  <input
                    ref={passwordRef}
                    id="password"
                    type={showPassword ? 'text' : 'password'}
                    autoComplete="current-password"
                    value={password}
                    onChange={(event) => handleFieldChange('password', event.target.value)}
                    onBlur={() => handleFieldBlur('password')}
                    aria-invalid={Boolean(fieldErrors.password)}
                    aria-describedby={fieldErrors.password ? 'password-error' : undefined}
                    className="lg-input"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword((previous) => !previous)}
                    aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'}
                    aria-pressed={showPassword}
                    className="lg-pw-toggle"
                  >
                    {showPassword ? (
                      <EyeOff className="h-[18px] w-[18px]" aria-hidden="true" />
                    ) : (
                      <Eye className="h-[18px] w-[18px]" aria-hidden="true" />
                    )}
                  </button>
                </div>
                {fieldErrors.password ? <p id="password-error" className="lg-error">{fieldErrors.password}</p> : null}
                <p className="mt-2 text-right text-[0.8125rem] text-[#46534B]">
                  Lupa kata sandi? Hubungi administrator instansi.
                </p>
              </div>

              <div className="lg-step">
                <button type="submit" disabled={loading} aria-busy={loading} className="lg-button">
                  {loading ? (
                    <>
                      <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                      Memproses
                    </>
                  ) : (
                    'Masuk'
                  )}
                </button>
              </div>
            </form>

            <div className="lg-step mt-6 text-center">
              <p className="mb-1 text-[0.8125rem]">Akses hanya untuk pengguna terdaftar.</p>
              <Link to="/" className="lg-link">Kembali ke portal publik</Link>
            </div>

            {SHOW_SOCIAL ? <SocialIcons /> : null}
          </div>
        </div>
      </main>
    </div>
  );
}