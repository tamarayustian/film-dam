import { useEffect, useRef } from 'react';

export interface ReviewKeyboardItem {
  resource_id: number;
  can_decide?: boolean;
}

export interface UseReviewKeyboardOptions<T extends ReviewKeyboardItem = ReviewKeyboardItem> {
  items: T[];
  selectedIndex: number;
  enabled?: boolean;
  onKeep?: (item: T) => void;
  onReject?: (item: T) => void;
  onDefer?: (item: T) => void;
  onUndo?: (item: T) => void;
  onCompare?: (item: T) => void;
  onSelectIndex?: (index: number) => void;
}

const DECISION_KEYS = new Set(['k', 'r', 'd', 'u']);

export function isEditableTarget(target: EventTarget | null): boolean {
  if (!(target instanceof Element)) {
    return false;
  }
  const tag = target.tagName.toLowerCase();
  if (tag === 'input' || tag === 'textarea' || tag === 'select') {
    return true;
  }
  if ((target as HTMLElement).isContentEditable) {
    return true;
  }
  const editable = target.closest('[contenteditable]');
  if (!editable) {
    return false;
  }
  const value = editable.getAttribute('contenteditable');
  return value === null || value === '' || value.toLowerCase() !== 'false';
}

/**
 * Global reviewer keyboard workflow: K keep, R reject, D defer toggle,
 * U undo to pending, C compare, arrows navigate the visible grid. The hook
 * listens on window and reads the latest items/selection/callbacks through a
 * ref so handlers never see stale closures. Keystrokes are ignored while
 * typing, during IME composition, with modifier keys held, or when an item
 * cannot be decided.
 */
export function useReviewKeyboard<T extends ReviewKeyboardItem>({
  items,
  selectedIndex,
  enabled = true,
  onKeep,
  onReject,
  onDefer,
  onUndo,
  onCompare,
  onSelectIndex,
}: UseReviewKeyboardOptions<T>): void {
  const latest = useRef({
    items,
    selectedIndex,
    enabled,
    onKeep,
    onReject,
    onDefer,
    onUndo,
    onCompare,
    onSelectIndex,
  });
  latest.current = {
    items,
    selectedIndex,
    enabled,
    onKeep,
    onReject,
    onDefer,
    onUndo,
    onCompare,
    onSelectIndex,
  };

  useEffect(() => {
    function handleKeyDown(event: KeyboardEvent) {
      const state = latest.current;
      if (!state.enabled) {
        return;
      }
      if (event.defaultPrevented || event.isComposing) {
        return;
      }
      if (
        typeof document !== 'undefined' &&
        document.querySelector('[role="dialog"][aria-modal="true"]')
      ) {
        return;
      }
      if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) {
        return;
      }
      if (isEditableTarget(event.target)) {
        return;
      }

      const key = event.key.length === 1 ? event.key.toLowerCase() : event.key;

      if (key === 'ArrowRight' || key === 'ArrowDown') {
        const next = state.selectedIndex + 1;
        if (next >= 0 && next < state.items.length && state.onSelectIndex) {
          event.preventDefault();
          state.onSelectIndex(next);
        }
        return;
      }
      if (key === 'ArrowLeft' || key === 'ArrowUp') {
        const next = state.selectedIndex - 1;
        if (next >= 0 && next < state.items.length && state.onSelectIndex) {
          event.preventDefault();
          state.onSelectIndex(next);
        }
        return;
      }

      if (DECISION_KEYS.has(key) && event.repeat) {
        return;
      }

      const item = state.items[state.selectedIndex];
      if (!item) {
        return;
      }

      if (key === 'c') {
        if (!state.onCompare) {
          return;
        }
        event.preventDefault();
        state.onCompare(item);
        return;
      }

      if (item.can_decide === false) {
        return;
      }

      switch (key) {
        case 'k':
          if (state.onKeep) {
            event.preventDefault();
            state.onKeep(item);
          }
          break;
        case 'r':
          if (state.onReject) {
            event.preventDefault();
            state.onReject(item);
          }
          break;
        case 'd':
          if (state.onDefer) {
            event.preventDefault();
            state.onDefer(item);
          }
          break;
        case 'u':
          if (state.onUndo) {
            event.preventDefault();
            state.onUndo(item);
          }
          break;
        default:
          break;
      }
    }

    window.addEventListener('keydown', handleKeyDown);
    return () => {
      window.removeEventListener('keydown', handleKeyDown);
    };
  }, []);
}
