import { useEffect, useId, useRef, type ReactNode } from 'react';
import { X } from 'lucide-react';

type ModalProps = {
  isOpen: boolean;
  onClose: () => void;
  title: string;
  children: ReactNode;
  onConfirm?: () => void | Promise<void>;
  confirmText?: string;
  cancelText?: string;
  confirmVariant?: 'primary' | 'danger';
  isLoading?: boolean;
  maxWidth?: 'sm' | 'md' | 'lg' | 'xl';
};

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])';

export default function Modal({
  isOpen,
  onClose,
  title,
  children,
  onConfirm,
  confirmText = 'Simpan',
  cancelText = 'Batal',
  confirmVariant = 'primary',
  isLoading = false,
  maxWidth = 'md',
}: ModalProps) {
  const dialogRef = useRef<HTMLDivElement>(null);
  const titleId = useId();

  useEffect(() => {
    if (!isOpen) return;

    const previousFocus = document.activeElement as HTMLElement | null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    const dialog = dialogRef.current;
    const firstField = dialog?.querySelector<HTMLElement>('.db-modal-body input, .db-modal-body select, .db-modal-body textarea');
    (firstField ?? dialog?.querySelector<HTMLElement>(FOCUSABLE))?.focus();

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !isLoading) {
        onClose();
        return;
      }
      if (event.key !== 'Tab' || !dialog) return;

      const items = dialog.querySelectorAll<HTMLElement>(FOCUSABLE);
      if (items.length === 0) return;
      const first = items[0];
      const last = items[items.length - 1];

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
      document.body.style.overflow = previousOverflow;
      previousFocus?.focus();
    };
  }, [isOpen, isLoading, onClose]);

  if (!isOpen) return null;

  return (
    <div className="db-modal-layer">
      <button type="button" className="db-modal-backdrop" tabIndex={-1} aria-label="Tutup dialog" onClick={() => !isLoading && onClose()} />
      <div ref={dialogRef} role="dialog" aria-modal="true" aria-labelledby={titleId} className="db-modal" data-size={maxWidth}>
        <header className="db-modal-head">
          <h2 id={titleId}>{title}</h2>
          <button type="button" className="db-icon-btn" onClick={onClose} disabled={isLoading} aria-label="Tutup"><X aria-hidden="true" /></button>
        </header>

        <div className="db-modal-body">{children}</div>

        <footer className="db-modal-foot">
          <button type="button" className="db-btn" onClick={onClose} disabled={isLoading}>{cancelText}</button>
          {onConfirm ? (
            <button
              type="button"
              className="db-btn"
              data-variant={confirmVariant === 'danger' ? 'danger' : 'dark'}
              onClick={() => void onConfirm()}
              disabled={isLoading}
              aria-busy={isLoading}
            >
              {isLoading ? 'Memproses...' : confirmText}
            </button>
          ) : null}
        </footer>
      </div>
    </div>
  );
}