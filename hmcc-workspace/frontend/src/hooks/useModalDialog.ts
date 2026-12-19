import { useEffect, useRef, type RefObject } from 'react';

const FOCUSABLE_SELECTOR = [
  'a[href]',
  'area[href]',
  'button:not([disabled])',
  'input:not([disabled]):not([type="hidden"])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  'iframe',
  'object',
  'embed',
  '[contenteditable="true"]',
  '[tabindex]:not([tabindex="-1"])',
].join(',');

export interface ModalDialogOptions {
  closeDisabled?: boolean;
}

/**
 * Accessible modal behaviour: moves focus into the dialog, traps Tab/Shift+Tab,
 * closes on Escape (unless closeDisabled), and restores focus on unmount.
 * The dialog element should have role="dialog", aria-modal="true" and
 * tabIndex={-1}.
 */
const dialogStack: symbol[] = [];

export function useModalDialog(
  dialogRef: RefObject<HTMLElement | null>,
  onClose: () => void,
  options: ModalDialogOptions = {},
): void {
  const latest = useRef({
    onClose,
    closeDisabled: options.closeDisabled === true,
  });
  latest.current = {
    onClose,
    closeDisabled: options.closeDisabled === true,
  };

  useEffect(() => {
    const token = Symbol('modal-dialog');
    dialogStack.push(token);
    const dialog = dialogRef.current;
    const previousFocus =
      typeof document !== 'undefined' && document.activeElement instanceof HTMLElement
        ? document.activeElement
        : null;

    function focusable(root: HTMLElement): HTMLElement[] {
      return Array.from(root.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter(
        (element) =>
          !element.hasAttribute('disabled') &&
          element.getAttribute('aria-hidden') !== 'true' &&
          !element.closest('[hidden]'),
      );
    }

    if (dialog) {
      const requested = dialog.querySelector<HTMLElement>('[data-autofocus]');
      const initial = requested ?? focusable(dialog)[0] ?? dialog;
      if (!dialog.contains(document.activeElement)) {
        initial.focus();
      }
    }

    function handleKeyDown(event: KeyboardEvent) {
      if (dialogStack[dialogStack.length - 1] !== token) {
        return;
      }
      if (event.key === 'Escape') {
        if (latest.current.closeDisabled) {
          return;
        }
        event.preventDefault();
        event.stopPropagation();
        latest.current.onClose();
        return;
      }
      if (event.key !== 'Tab') {
        return;
      }
      const root = dialogRef.current;
      if (!root) {
        return;
      }
      const items = focusable(root);
      if (items.length === 0) {
        event.preventDefault();
        root.focus();
        return;
      }
      const first = items[0];
      const last = items[items.length - 1];
      const active = document.activeElement instanceof HTMLElement ? document.activeElement : null;
      if (event.shiftKey) {
        if (active === first || !active || !root.contains(active)) {
          event.preventDefault();
          last.focus();
        }
      } else if (active === last || !active || !root.contains(active)) {
        event.preventDefault();
        first.focus();
      }
    }

    window.addEventListener('keydown', handleKeyDown);
    return () => {
      window.removeEventListener('keydown', handleKeyDown);
      const index = dialogStack.indexOf(token);
      if (index >= 0) {
        dialogStack.splice(index, 1);
      }
      if (previousFocus && previousFocus.isConnected && typeof previousFocus.focus === 'function') {
        previousFocus.focus();
      }
    };
  }, [dialogRef]);
}
