export function tooltip(popup: HTMLElement) {
  const listeners = new AbortController();
  const options = { capture: true, signal: listeners.signal };
  let owner: HTMLElement | null = null;

  const label = document.createTextNode('');
  const shortcut = document.createElement('span');
  const key = document.createElement('kbd');
  shortcut.append(' · Shortcut ', key);
  popup.append(label, shortcut);

  let timer: number | undefined;
  let anchor = { x: 0, y: 0, below: 0 };

  function hide() {
    window.clearTimeout(timer);
    timer = undefined;
    if (!owner) return;
    owner.removeAttribute('aria-describedby');
    owner = null;
    popup.hidePopover();
  }

  function render() {
    timer = undefined;
    if (!owner?.isConnected || !owner.dataset.tip) return hide();
    if (!popup.matches(':popover-open')) {
      owner.setAttribute('aria-describedby', popup.id);
      popup.showPopover();
    }
    if (label.data !== owner.dataset.tip) label.data = owner.dataset.tip;
    const binding = owner.dataset.shortcut ?? '';
    shortcut.hidden = !binding;
    if (key.textContent !== binding) key.textContent = binding;
    const { x, y, below } = anchor;
    const { width, height } = popup.getBoundingClientRect();
    const gap = 8;
    popup.style.left = Math.max(gap, Math.min(x + gap, document.documentElement.clientWidth - width - gap)) + 'px';
    const top = y >= height + gap * 2 ? y - height - gap : below + gap;
    popup.style.top = Math.max(gap, Math.min(top, window.innerHeight - height - gap)) + 'px';
  }

  function show(target: EventTarget | null, x: number, y: number, below: number) {
    const next = target instanceof Element ? target.closest<HTMLElement>('[data-tip]') : null;
    if (!next?.dataset.tip) return hide();
    anchor = { x, y, below };
    if (next !== owner) {
      hide();
      owner = next;
      timer = window.setTimeout(render, 500);
    } else if (timer === undefined) {
      render();
    }
  }

  document.addEventListener('pointermove', event => {
    if (event.buttons || event.pointerType === 'touch') return hide();
    show(event.target, event.clientX, event.clientY, event.clientY);
  }, options);
  document.addEventListener('pointerout', event => {
    if (!(event.relatedTarget instanceof Node) || !owner?.contains(event.relatedTarget)) hide();
  }, options);
  document.addEventListener('focusin', event => {
    if (!(event.target instanceof HTMLElement) || !event.target.matches(':focus-visible')) return hide();
    const rect = event.target.getBoundingClientRect();
    show(event.target, rect.left, rect.top, rect.bottom);
  }, options);
  document.addEventListener('focusout', hide, options);
  document.addEventListener('pointerdown', hide, options);
  document.addEventListener('scroll', hide, options);
  document.addEventListener('keydown', event => { if (event.key === 'Escape') hide(); }, options);
  window.addEventListener('blur', hide, options);
  window.addEventListener('resize', hide, options);
  return { destroy() { listeners.abort(); hide(); } };
}
