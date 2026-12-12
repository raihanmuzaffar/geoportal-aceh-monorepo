import { AlertTriangle, CheckCircle2, Clock, Info, XCircle } from 'lucide-react';
import { statusLabel, statusTone, type StatusTone } from './mlWorkspaceConstants';

type Props = {
  status: string | null | undefined;
  customLabel?: string;
  toneOverride?: StatusTone;
  showCode?: boolean;
};

export default function StatusBadge({
  status,
  customLabel,
  toneOverride,
  showCode = false,
}: Props) {
  const tone = toneOverride ?? statusTone(status);
  const label = customLabel ?? statusLabel(status);
  const Icon =
    tone === 'success'
      ? CheckCircle2
      : tone === 'danger'
        ? XCircle
        : tone === 'info'
          ? Clock
          : tone === 'warning'
            ? AlertTriangle
            : Info;

  return (
    <span className="ml-ops-badge" data-tone={tone}>
      <Icon aria-hidden="true" className="ml-ops-badge-icon" />
      <span>{label}</span>
      {showCode && status && status !== label ? (
        <span className="ml-ops-badge-code">({status})</span>
      ) : null}
    </span>
  );
}
