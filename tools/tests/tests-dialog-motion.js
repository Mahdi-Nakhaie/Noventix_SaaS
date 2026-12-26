// The shared popup motion: every dialog arrives and leaves like the
// delete-post dialog. These checks read the shipped stylesheet and script and
// drive the script against a tiny dialog double — no browser.
//
//   node tools/tests/tests-dialog-motion.js

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.resolve(__dirname, '../..');
const CSS = fs.readFileSync(path.join(ROOT, 'public/assets/dialog-motion.css'), 'utf8');
const JS = fs.readFileSync(path.join(ROOT, 'public/assets/dialog-motion.js'), 'utf8');
const VIEWS = fs.readFileSync(path.join(ROOT, 'src/views.php'), 'utf8');
const ADMIN = fs.readFileSync(path.join(ROOT, 'src/admin_layout.php'), 'utf8');

let pass = 0, fail = 0;
const ok = (condition, label, detail) => {
  if (condition) { pass++; console.log('  ok  ' + label); }
  else { fail++; console.log('  FAIL ' + label + (detail === undefined ? '' : ' — ' + detail)); }
  return condition;
};

console.log('stylesheet — the delete-post motion, shared by every popup');
{
  ok(CSS.includes('@keyframes nx-pop-in') && CSS.includes('@keyframes nx-pop-out'), 'the card has an arrival and a leaving keyframe');
  ok(CSS.includes('translateY(26px) scale(0.88)') && CSS.includes('translateY(-5px) scale(1.015)'), 'the arrival springs up from below with a touch of overshoot');
  ok(CSS.includes('translateY(12px) scale(0.95)'), 'the departure drops away a little faster');
  ok(/@keyframes nx-pop-in[\s\S]*?420ms cubic-bezier\(0\.16, 1, 0\.3, 1\)/.test(CSS), 'the arrival is 420ms on the delete dialog curve');
  ok(/dialog\.is-closing\s*\{[^}]*nx-pop-out 180ms ease-in[^}]*!important/.test(CSS), 'the exit is the same 180ms drop');
  ok(/dialog\[open\]::backdrop\s*\{[^}]*nx-pop-backdrop-in 320ms ease-out[^}]*!important/.test(CSS), 'the backdrop fades and blurs in');
  ok(/dialog\.is-closing::backdrop\s*\{[^}]*nx-pop-backdrop-out 180ms[^}]*!important/.test(CSS), 'and fades back out on close');
  ok(CSS.includes('blur(6px)'), 'the open popup sits on the same blurred page');
  ok(/dialog\[open\]\s*\{[^}]*animation:[^!]*!important/.test(CSS), 'the rule wins over each component sheet without editing them');
  ['dialog .pp-modal__panel', 'dialog .pn-limit__panel', 'dialog .pn-sheet__panel'].forEach(selector => {
    ok(CSS.includes(selector), 'the inner panel ' + selector.replace('dialog ', '') + ' is named');
  });
  ok(CSS.includes('.pn-levelup') && CSS.includes('.pn-levelup__card'), 'the level-up layer gets the same motion');
  ok(CSS.includes('.nvch__zoom') && CSS.includes('.nvch__zoom-inner'), 'the chart lightbox gets the same motion');
  ok(CSS.includes('.MuiBackdrop-root') && CSS.includes('.MuiDialog-paper'), 'the workspace app dialogs get the same motion');
  ok(/@media \(prefers-reduced-motion: reduce\)[\s\S]*animation: none !important;/.test(CSS), 'motion is switched off when the reader asks for it');
}

console.log('pages — both document heads load the shared motion');
{
  ok(VIEWS.includes("dialog-motion.css?v='.$assetVer('dialog-motion.css')") && VIEWS.includes("dialog-motion.js?v='.$assetVer('dialog-motion.js')"), 'the main head links the sheet and the script');
  ok(/\$dialogMotionAssets\.'<\/head>/.test(VIEWS), 'they are printed before the head closes');
  ok(ADMIN.includes("dialog-motion.css?v='.admin_asset_version('dialog-motion.css')") && ADMIN.includes("dialog-motion.js?v='.admin_asset_version('dialog-motion.js')"), 'the admin head links them too');
}

console.log('script — close plays the exit, then closes for real');
{
  const env = boot();
  const dialog = env.dialog;
  dialog.showModal();
  dialog.close('keep');
  ok(dialog.classList.contains('is-closing'), 'close() puts the exit class on the dialog first');
  ok(dialog.open && dialog.nativeCloses.length === 0, 'the dialog is still open while the exit plays');
  ok(dialog.returnValue === 'keep', 'the return value is available straight away, like the native close()');
  env.advance(179);
  ok(dialog.open && dialog.nativeCloses.length === 0, 'it is not closed early');
  env.advance(1);
  ok(!dialog.open && dialog.nativeCloses.length === 1, 'after 180ms the native close runs once');
  ok(!dialog.classList.contains('is-closing'), 'and the exit class is cleaned up');

  const again = dialog;
  again.showModal();
  again.close();
  again.close();
  env.advance(180);
  ok(dialog.nativeCloses.length === 2, 'a second close during the exit never closes twice');
}

console.log('script — reduced motion closes at once');
{
  const env = boot({ reduce: true });
  const dialog = env.dialog;
  dialog.showModal();
  dialog.close();
  ok(!dialog.open && dialog.nativeCloses.length === 1, 'close() closes immediately');
  ok(!dialog.classList.contains('is-closing'), 'no exit class is applied');
  ok(env.pending() === 0, 'and no timer is left behind');
  dialog.showModal();
  const cancel = env.fire('cancel', { target: dialog });
  ok(cancel.defaultPrevented === false, 'Escape is left to the browser\'s own immediate close with no wait');
  ok(!dialog.classList.contains('is-closing'), 'no exit class is applied');
}

console.log('script — Escape and method="dialog" forms leave the same way');
{
  const env = boot();
  const dialog = env.dialog;
  dialog.showModal();
  const cancel = env.fire('cancel', { target: dialog });
  ok(cancel.defaultPrevented === true, 'Escape is held for the exit');
  ok(dialog.classList.contains('is-closing') && dialog.open, 'the dialog starts leaving instead of vanishing');
  env.advance(180);
  ok(!dialog.open && dialog.nativeCloses.length === 1, 'and closes when the exit is done');

  dialog.showModal();
  const form = {
    tagName: 'FORM',
    getAttribute: name => (name === 'method' ? 'dialog' : null),
    closest: selector => (selector === 'dialog' ? dialog : null)
  };
  const submit = env.fire('submit', { target: form, submitter: { value: 'cancel' } });
  ok(submit.defaultPrevented === true, 'the form submit is held too');
  ok(dialog.classList.contains('is-closing'), 'the dialog begins its exit');
  ok(dialog.returnValue === 'cancel', 'the submitter\'s value becomes the return value');
  env.advance(180);
  ok(!dialog.open && dialog.nativeCloses.length === 2, 'then the dialog closes');
}

console.log('script — reopening mid-exit cancels the exit');
{
  const env = boot();
  const dialog = env.dialog;
  dialog.showModal();
  dialog.close();
  dialog.showModal();
  ok(!dialog.classList.contains('is-closing'), 'the exit class is cleared');
  ok(dialog.open, 'the dialog stays open and no error is thrown');
  env.advance(500);
  ok(dialog.open && dialog.nativeCloses.length === 0, 'the old timer does not close the reopened dialog');

  // Loading the script a second time on the same prototype must not wrap the
  // close a second time, or the exit would be played twice in a row.
  const fresh = env.bootAgain();
  fresh.showModal();
  fresh.close();
  env.advance(180);
  ok(!fresh.open && fresh.nativeCloses.length === 1, 'a second load of the script does not double-wrap close()');
}

function boot({ reduce = false } = {}) {
  const timers = [];
  let now = 0, nextId = 1;
  const docListeners = {};
  const document = {
    addEventListener(type, fn) { (docListeners[type] ||= []).push(fn); }
  };
  function fire(type, event) {
    const e = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...event };
    for (const fn of (docListeners[type] || [])) fn(e);
    return e;
  }
  class FakeDialog {
    constructor() {
      this.tagName = 'DIALOG';
      this.open = false;
      this.hidden = true;
      this.returnValue = '';
      this.attrs = {};
      this.classes = new Set();
      const classes = this.classes;
      this.classList = { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) };
      this.nativeCloses = [];
    }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    removeAttribute(name) { delete this.attrs[name]; }
    close(value) { this.nativeCloses.push(value); this.open = false; this.hidden = true; }
    showModal() { if (this.open) throw new Error('InvalidStateError'); this.open = true; this.hidden = false; }
  }
  const window = {
    HTMLDialogElement: FakeDialog,
    matchMedia: () => ({ matches: reduce }),
    setTimeout(fn, ms) { const entry = { id: nextId++, fn, at: now + ms, done: false }; timers.push(entry); return entry.id; },
    clearTimeout() {}
  };
  const context = vm.createContext({ window, document, console });
  // The script reads window.HTMLDialogElement but calls the bare constructors
  // nothing else; it also touches document only through addEventListener.
  vm.runInContext(JS, context);
  const dialog = new FakeDialog();
  return {
    dialog,
    fire,
    pending: () => timers.filter(t => !t.done).length,
    advance(ms) {
      const target = now + ms;
      for (;;) {
        const due = timers.filter(t => !t.done && t.at <= target).sort((a, b) => a.at - b.at)[0];
        if (!due) break;
        due.done = true;
        now = due.at;
        due.fn();
      }
      now = target;
    },
    bootAgain() {
      // Running the script again on the same prototype must not double-wrap.
      vm.runInContext(JS, context);
      return new FakeDialog();
    }
  };
}

console.log('\n' + (fail === 0 ? 'ALL PASS' : 'FAILURES: ' + fail) + ' (' + pass + ' passed)');
process.exit(fail === 0 ? 0 : 1);
