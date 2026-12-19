import { useRef, type ReactNode } from 'react';
import { useModalDialog } from '../hooks/useModalDialog';

interface DialogProps {
  labelledBy: string;
  onClose: () => void;
  closeDisabled?: boolean;
  className?: string;
  backdropClassName?: string;
  testId?: string;
  children: ReactNode;
}

/**
 * Shared modal shell used by review finalization, upload and compare dialogs.
 * Mount only while open so focus is captured and restored automatically.
 */
export default function Dialog({
  labelledBy,
  onClose,
  closeDisabled = false,
  className = 'hmcc-modal',
  backdropClassName = 'hmcc-modal-backdrop',
  testId,
  children,
}: DialogProps) {
  const dialogRef = useRef<HTMLDivElement>(null);
  useModalDialog(dialogRef, onClose, { closeDisabled });

  return (
    <div className={backdropClassName}>
      <div
        ref={dialogRef}
        className={className}
        role="dialog"
        aria-modal="true"
        aria-labelledby={labelledBy}
        tabIndex={-1}
        data-testid={testId}
      >
        {children}
      </div>
    </div>
  );
}
