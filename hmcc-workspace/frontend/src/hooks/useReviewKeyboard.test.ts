import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, renderHook } from '@testing-library/react';
import { createElement, useState } from 'react';
import { isEditableTarget, useReviewKeyboard, type ReviewKeyboardItem } from './useReviewKeyboard';

interface TestItem extends ReviewKeyboardItem {
  resource_id: number;
  can_decide?: boolean;
  updated_at?: string;
}

const items: TestItem[] = [
  { resource_id: 101, can_decide: true, updated_at: 'u1' },
  { resource_id: 102, can_decide: false, updated_at: 'u2' },
  { resource_id: 103, can_decide: true, updated_at: 'u3' },
];

function setup(overrides: Partial<Parameters<typeof useReviewKeyboard<TestItem>>[0]> = {}) {
  const onKeep = vi.fn();
  const onReject = vi.fn();
  const onDefer = vi.fn();
  const onUndo = vi.fn();
  const onCompare = vi.fn();
  const onSelectIndex = vi.fn();
  const props = {
    items,
    selectedIndex: 0,
    onKeep,
    onReject,
    onDefer,
    onUndo,
    onCompare,
    onSelectIndex,
    ...overrides,
  };
  const hook = renderHook((current: typeof props) => useReviewKeyboard<TestItem>(current), {
    initialProps: props,
  });
  return { ...props, hook, rerender: hook.rerender, unmount: hook.unmount };
}

afterEach(() => {
  cleanup();
  document.body.innerHTML = '';
});

describe('useReviewKeyboard', () => {
  it('maps k/r/d/u to the selected item callbacks', () => {
    const state = setup();

    fireEvent.keyDown(window, { key: 'k' });
    expect(state.onKeep).toHaveBeenCalledTimes(1);
    expect(state.onKeep).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 101 }));

    fireEvent.keyDown(window, { key: 'r' });
    expect(state.onReject).toHaveBeenCalledTimes(1);
    expect(state.onReject).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 101 }));

    fireEvent.keyDown(window, { key: 'd' });
    expect(state.onDefer).toHaveBeenCalledTimes(1);
    expect(state.onDefer).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 101 }));

    fireEvent.keyDown(window, { key: 'u' });
    expect(state.onUndo).toHaveBeenCalledTimes(1);
    expect(state.onUndo).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 101 }));
  });

  it('uses uppercase key values and supports optional compare shortcut', () => {
    const state = setup();

    fireEvent.keyDown(window, { key: 'K' });
    expect(state.onKeep).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 101 }));

    fireEvent.keyDown(window, { key: 'c' });
    expect(state.onCompare).toHaveBeenCalledTimes(1);
    expect(state.onCompare).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 101 }));
  });

  it('ignores keystrokes while typing in inputs, textareas, selects and contenteditable', () => {
    const state = setup();

    const input = document.createElement('input');
    const textarea = document.createElement('textarea');
    const select = document.createElement('select');
    const contentEditable = document.createElement('div');
    contentEditable.setAttribute('contenteditable', 'true');
    const nested = document.createElement('span');
    contentEditable.appendChild(nested);
    document.body.append(input, textarea, select, contentEditable);

    expect(isEditableTarget(input)).toBe(true);
    expect(isEditableTarget(nested)).toBe(true);
    expect(isEditableTarget(window)).toBe(false);

    input.focus();
    fireEvent.keyDown(input, { key: 'k' });
    textarea.focus();
    fireEvent.keyDown(textarea, { key: 'r' });
    select.focus();
    fireEvent.keyDown(select, { key: 'd' });
    fireEvent.keyDown(nested, { key: 'u' });

    expect(state.onKeep).not.toHaveBeenCalled();
    expect(state.onReject).not.toHaveBeenCalled();
    expect(state.onDefer).not.toHaveBeenCalled();
    expect(state.onUndo).not.toHaveBeenCalled();
  });

  it('ignores keys when a modifier is held', () => {
    const state = setup();

    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    fireEvent.keyDown(window, { key: 'r', metaKey: true });
    fireEvent.keyDown(window, { key: 'd', altKey: true });
    fireEvent.keyDown(window, { key: 'u', shiftKey: true });

    expect(state.onKeep).not.toHaveBeenCalled();
    expect(state.onReject).not.toHaveBeenCalled();
    expect(state.onDefer).not.toHaveBeenCalled();
    expect(state.onUndo).not.toHaveBeenCalled();
  });

  it('does not decide items when can_decide is false, selection is empty, or callback is missing', () => {
    const blocked = setup({ selectedIndex: 1 });
    fireEvent.keyDown(window, { key: 'k' });
    fireEvent.keyDown(window, { key: 'r' });
    fireEvent.keyDown(window, { key: 'd' });
    fireEvent.keyDown(window, { key: 'u' });
    expect(blocked.onKeep).not.toHaveBeenCalled();
    expect(blocked.onReject).not.toHaveBeenCalled();
    expect(blocked.onDefer).not.toHaveBeenCalled();
    expect(blocked.onUndo).not.toHaveBeenCalled();

    blocked.unmount();

    const empty = setup({ items: [], selectedIndex: 0 });
    fireEvent.keyDown(window, { key: 'k' });
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(empty.onKeep).not.toHaveBeenCalled();
    expect(empty.onSelectIndex).not.toHaveBeenCalled();

    empty.unmount();

    setup({
      items: [{ resource_id: 201, can_decide: true }],
      selectedIndex: 0,
      onKeep: undefined,
    });
    expect(() => fireEvent.keyDown(window, { key: 'k' })).not.toThrow();
  });

  it('navigates with arrows and uses latest callbacks/selection without stale closures', () => {
    const onSelectIndex = vi.fn();
    const first = setup({ selectedIndex: 0, onSelectIndex });
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(onSelectIndex).toHaveBeenLastCalledWith(1);
    fireEvent.keyDown(window, { key: 'ArrowDown' });
    expect(onSelectIndex).toHaveBeenLastCalledWith(1);
    fireEvent.keyDown(window, { key: 'ArrowLeft' });
    expect(onSelectIndex).not.toHaveBeenCalledWith(0);

    first.unmount();

    const bounded = setup({ items, selectedIndex: 2, onSelectIndex: vi.fn() });
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(bounded.onSelectIndex).not.toHaveBeenCalled();
    fireEvent.keyDown(window, { key: 'ArrowLeft' });
    expect(bounded.onSelectIndex).toHaveBeenCalledWith(1);
    bounded.unmount();

    const onKeep = vi.fn();
    const callbacks = {
      onKeep,
      onReject: vi.fn(),
      onDefer: vi.fn(),
      onUndo: vi.fn(),
    };
    function Harness() {
      const [index, setIndex] = useState(0);
      useReviewKeyboard<TestItem>({
        items,
        selectedIndex: index,
        onSelectIndex: setIndex,
        ...callbacks,
      });
      return createElement('output', { 'data-testid': 'selected-index' }, index);
    }
    const rendered = render(createElement(Harness));
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(rendered.getByTestId('selected-index')).toHaveTextContent('2');
    fireEvent.keyDown(window, { key: 'k' });
    expect(onKeep).toHaveBeenCalledTimes(1);
    expect(onKeep).toHaveBeenCalledWith(expect.objectContaining({ resource_id: 103 }));
  });

  it('does not handle events that were already prevented or IME composition', () => {
    const state = setup();
    fireEvent.keyDown(window, { key: 'k', isComposing: true });
    const event = new KeyboardEvent('keydown', { key: 'r', cancelable: true });
    event.preventDefault();
    window.dispatchEvent(event);
    expect(state.onKeep).not.toHaveBeenCalled();
    expect(state.onReject).not.toHaveBeenCalled();
  });
});
