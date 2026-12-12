import { Component, type ErrorInfo, type ReactNode } from 'react';
import { AlertTriangle, RefreshCw } from 'lucide-react';

interface ErrorBoundaryProps {
  children: ReactNode;
  title?: string;
  description?: string;
  resetKey?: string | number;
  variant?: 'panel' | 'page';
}

interface ErrorBoundaryState {
  hasError: boolean;
  error: Error | null;
}

/**
 * Isolates rendering exceptions so a single widget or route does not blank out
 * the entire dashboard shell. Errors are always logged in development.
 */
export class ErrorBoundary extends Component<ErrorBoundaryProps, ErrorBoundaryState> {
  state: ErrorBoundaryState = {
    hasError: false,
    error: null,
  };

  static getDerivedStateFromError(error: Error): ErrorBoundaryState {
    return {
      hasError: true,
      error,
    };
  }

  componentDidCatch(error: Error, errorInfo: ErrorInfo) {
    console.error('[ErrorBoundary]', error, errorInfo);
  }

  componentDidUpdate(prevProps: ErrorBoundaryProps) {
    if (this.state.hasError && prevProps.resetKey !== this.props.resetKey) {
      this.setState({ hasError: false, error: null });
    }
  }

  private handleReset = () => {
    this.setState({ hasError: false, error: null });
  };

  render() {
    if (!this.state.hasError) {
      return this.props.children;
    }

    const title = this.props.title ?? 'Bagian halaman gagal ditampilkan';
    const description =
      this.props.description ??
      'Terjadi kendala saat merender tampilan ini. Coba muat ulang bagian ini atau periksa kembali data yang diterima.';

    return (
      <section
        role="alert"
        className={this.props.variant === 'page' ? 'db-panel' : 'db-panel mt-4'}
        aria-label={title}
      >
        <div className="db-panel-head">
          <h2 className="db-panel-title">{title}</h2>
          <span className="db-status" data-tone="danger">Gagal render</span>
        </div>
        <div className="db-panel-body space-y-3 text-sm">
          <div className="flex items-start gap-2.5 text-neutral-700">
            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-rose-600" aria-hidden="true" />
            <div className="space-y-1">
              <p className="m-0 font-medium text-neutral-900">{description}</p>
              {import.meta.env.DEV && this.state.error?.message ? (
                <p className="m-0 font-mono text-xs text-rose-700">
                  {this.state.error.message}
                </p>
              ) : null}
            </div>
          </div>
          <div>
            <button type="button" className="db-btn" onClick={this.handleReset}>
              <RefreshCw aria-hidden="true" />
              Muat ulang bagian
            </button>
          </div>
        </div>
      </section>
    );
  }
}

export default ErrorBoundary;
