import type { ReactNode } from 'react';
import { AlertTriangle, Database, Lock, RefreshCw, WifiOff } from 'lucide-react';
import { Link } from 'react-router-dom';
import type { MlErrorKind } from './mlWorkspaceConstants';

type LoadingProps = {
  message?: string;
};

export function WorkspaceLoadingState({ message = 'Memuat data operasional ML...' }: LoadingProps) {
  return (
    <div role="status" className="ml-ops-state-box" aria-live="polite">
      <div className="ml-ops-skel-grid" aria-hidden="true">
        <div className="ml-ops-skel-card" />
        <div className="ml-ops-skel-card" />
        <div className="ml-ops-skel-card" />
        <div className="ml-ops-skel-card" />
      </div>
      <p className="ml-ops-state-text">{message}</p>
    </div>
  );
}

type EmptyProps = {
  title: string;
  description: string;
  action?: ReactNode;
};

export function WorkspaceEmptyState({ title, description, action }: EmptyProps) {
  return (
    <div className="ml-ops-empty" role="status">
      <Database className="ml-ops-empty-icon" aria-hidden="true" />
      <h3 className="ml-ops-empty-title">{title}</h3>
      <p className="ml-ops-empty-desc">{description}</p>
      {action ? <div className="ml-ops-empty-action">{action}</div> : null}
    </div>
  );
}

type ErrorProps = {
  kind: MlErrorKind;
  title: string;
  message: string;
  code?: string;
  onRetry?: () => void;
  retrying?: boolean;
};

export function WorkspaceErrorState({
  kind,
  title,
  message,
  code,
  onRetry,
  retrying = false,
}: ErrorProps) {
  const Icon =
    kind === 'network' || kind === 'timeout'
      ? WifiOff
      : kind === 'forbidden' || kind === 'unauthorized'
        ? Lock
        : AlertTriangle;

  return (
    <div
      role="alert"
      className="ml-ops-error-card"
      data-kind={kind}
    >
      <div className="ml-ops-error-head">
        <Icon className="ml-ops-error-icon" aria-hidden="true" />
        <div>
          <h3 className="ml-ops-error-title">{title}</h3>
          <p className="ml-ops-error-msg">{message}</p>
          {code ? <p className="ml-ops-error-code">Kode status: {code}</p> : null}
        </div>
      </div>

      <div className="ml-ops-error-actions">
        {kind === 'unauthorized' ? (
          <Link to="/login" className="ml-ops-btn ml-ops-btn-primary">
            Masuk kembali
          </Link>
        ) : kind !== 'forbidden' && onRetry ? (
          <button
            type="button"
            className="ml-ops-btn ml-ops-btn-secondary"
            onClick={onRetry}
            disabled={retrying}
          >
            <RefreshCw aria-hidden="true" className={retrying ? 'is-spinning' : ''} />
            <span>{retrying ? 'Memuat...' : 'Coba lagi'}</span>
          </button>
        ) : null}
      </div>
    </div>
  );
}
