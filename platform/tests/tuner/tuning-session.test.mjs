import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  TuningSession,
  LISTENING_STATES,
  UNIT_STATUS,
} from '../../../theme/assets/js/tuner/tuning-session.js';

const fixtures = JSON.parse(readFileSync(fileURLToPath(new URL('../fixtures/tuner-tuning-cases.json', import.meta.url)), 'utf8'));
const revision = () => JSON.parse(JSON.stringify(fixtures.validRevision));
const TARGETS = {
  'fixture.string.1': 261.6255653005986,
  'fixture.string.2': 195.9977179908746,
  'fixture.string.3': 293.6647679174076,
  'fixture.string.4': 440,
};

function feed(session, hz, timestampMs, extra = {}) {
  return session.handleFrame({
    detectedHz: hz,
    clarity: 0.95,
    timestampMs,
    targetRevision: session.targetRevisionToken,
    signal: { ok: true },
    ...extra,
  });
}

test('requires consecutive stable evidence across the elapsed window', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  let result = feed(session, target, 0);
  assert.equal(result.accepted, true);
  assert.equal(result.completed, false);
  result = feed(session, target * 1.001, 250);
  assert.equal(result.completed, false);
  result = feed(session, target, 499);
  assert.equal(result.completed, false);
  result = feed(session, target, 500);
  assert.equal(result.completed, true);
  assert.equal(result.unitId, 'fixture.string.1');
  assert.equal(session.snapshot().progress.tunedCount, 1);
  assert.equal(session.snapshot().progress.units.find((unit) => unit.unitId === 'fixture.string.1').status, UNIT_STATUS.TUNED);
  // Continued in-tolerance listening does not emit duplicate completion events.
  assert.equal(feed(session, target, 550).completed, false);
  const again = feed(session, target, 1100);
  assert.equal(again.accepted, true);
  assert.equal(again.completed, false);
  assert.equal(again.alreadyTuned, true);
});

test('pending evidence is cleared when accepted frames stop arriving beyond the gap limit', () => {
  const session = new TuningSession({ revision: revision(), config: { maxEvidenceGapMs: 750 } });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  assert.equal(feed(session, target, 0).accepted, true);
  // A 900 ms frame gap is not consecutive evidence.
  assert.equal(feed(session, target, 900).accepted, true);
  assert.equal(feed(session, target, 1399).completed, false);
  assert.equal(feed(session, target, 1400).completed, true);
});

test('direction feedback reports lower/higher without completing and resets pending evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  feed(session, target, 0);
  feed(session, target, 200);
  const low = feed(session, target * 0.99, 250);
  assert.equal(low.accepted, false);
  assert.equal(low.state, LISTENING_STATES.BELOW);
  assert.equal(low.direction, 'lower');
  assert.ok(low.deltaCents < 0);
  assert.equal(session.snapshot().pendingMs, 0);
  // A jump from below to above resets the stable-pitch run; one frame is
  // 'stabilizing' and the second consecutive above frame reports direction.
  const highBoot = feed(session, target * 1.012, 300);
  assert.equal(highBoot.discarded, 'stabilizing');
  assert.equal(highBoot.direction, undefined);
  const high = feed(session, target * 1.012, 350);
  assert.equal(high.state, LISTENING_STATES.ABOVE);
  assert.equal(high.direction, 'higher');
  assert.ok(high.deltaCents > 0);
  // Prior evidence did not accumulate; must start a fresh window.
  assert.equal(feed(session, target, 400).completed, false);
  assert.equal(feed(session, target, 680).completed, false);
  assert.equal(feed(session, target, 900).completed, true);
});

test('stale target-revision frames are discarded after string change', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const oldToken = session.targetRevisionToken;
  const oldTarget = TARGETS[session.selectedUnitId];
  feed(session, oldTarget, 0);
  session.selectUnit('fixture.string.4');
  assert.equal(session.targetRevisionToken, oldToken + 1);
  const stale = session.handleFrame({
    detectedHz: oldTarget,
    clarity: 0.95,
    timestampMs: 100,
    targetRevision: oldToken,
    signal: { ok: true },
  });
  assert.equal(stale.accepted, false);
  assert.equal(stale.discarded, 'stale_target');
  // New selection is A4; stale C4 evidence must not complete the new string.
  assert.equal(session.snapshot().progress.tunedCount, 0);
  const right = feed(session, TARGETS['fixture.string.4'], 120);
  assert.equal(right.accepted, true);
  assert.equal(feed(session, TARGETS['fixture.string.4'], 620).completed, true);
});

test('evidence never carries across strings or backwards timestamps', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(1000);
  session.selectUnit('fixture.string.1');
  feed(session, TARGETS['fixture.string.1'], 1000);
  feed(session, TARGETS['fixture.string.1'], 1300);
  session.selectUnit('fixture.string.3');
  assert.equal(session.snapshot().pendingMs, 0);
  assert.equal(feed(session, TARGETS['fixture.string.3'], 1301).completed, false);
  assert.equal(feed(session, TARGETS['fixture.string.3'], 1500).completed, false);
  // Backwards timestamp clears the pending window.
  assert.equal(feed(session, TARGETS['fixture.string.3'], 1400).completed, false);
  assert.equal(feed(session, TARGETS['fixture.string.3'], 1600).completed, false);
  assert.equal(feed(session, TARGETS['fixture.string.3'], 1901).completed, true);
});

test('playback suppresses feedback and requires fresh evidence after settling', () => {
  const session = new TuningSession({ revision: revision(), config: { settlingMs: 300 } });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  feed(session, target, 0);
  feed(session, target, 400);
  session.setPlaybackActive(true, 450);
  const during = feed(session, target, 500);
  assert.equal(during.accepted, false);
  assert.equal(during.discarded, 'playback_suppressed');
  assert.equal(session.snapshot().pendingMs, 0);
  session.setPlaybackActive(false, 600);
  const settling = feed(session, target, 700);
  assert.equal(settling.discarded, 'settling');
  const fresh = feed(session, target, 900);
  assert.equal(fresh.accepted, true);
  assert.equal(fresh.completed, false);
  assert.equal(feed(session, target, 1400).completed, true);
});

test('signal failures, low clarity and implausible pitch are unreliable and reset evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  feed(session, target, 0);
  const weak = feed(session, target, 200, { signal: { ok: false, reason: 'weak' } });
  assert.equal(weak.accepted, false);
  assert.equal(weak.discarded, 'weak');
  assert.equal(weak.state, LISTENING_STATES.UNRELIABLE);
  assert.equal(session.snapshot().pendingMs, 0);

  feed(session, target, 300);
  const unclear = feed(session, target, 500, { clarity: 0.2 });
  assert.equal(unclear.discarded, 'unreliable_pitch');
  assert.equal(session.snapshot().pendingMs, 0);

  feed(session, target, 600);
  const octaveError = feed(session, target * 2, 800);
  assert.equal(octaveError.accepted, false);
  assert.equal(octaveError.discarded, 'octave_ambiguity');
  assert.equal(session.snapshot().progress.tunedCount, 0);

  // Octave ambiguity requires a quiet reset before any fresh evidence.
  const blocked = feed(session, target, 850, { clarity: 0.99 });
  assert.equal(blocked.discarded, 'needs_quiet_reset');
  const quietStart = feed(session, null, 900, { signal: { ok: false, reason: 'silent' } });
  assert.equal(quietStart.accepted, false);
  const quietReset = feed(session, null, 1100, { signal: { ok: false, reason: 'silent' } });
  assert.equal(quietReset.discarded, 'quiet_reset');
  const noPitch = feed(session, null, 1150);
  assert.equal(noPitch.discarded, 'unreliable_pitch');
  // Fresh clean evidence after quiet reset can progress again.
  assert.equal(feed(session, target, 1200).accepted, true);
  assert.equal(feed(session, target, 1700).completed, true);
});

test('transient single-frame pitch cannot claim a direction', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  const burst = feed(session, target * 1.0148, 50); // ~+25 cents
  assert.equal(burst.accepted, false);
  assert.equal(burst.discarded, 'stabilizing');
  assert.equal(burst.direction, undefined);
  const silence = feed(session, null, 100, { signal: { ok: false, reason: 'silent' } });
  assert.equal(silence.discarded, 'silent');
  assert.equal(session.snapshot().progress.tunedCount, 0);
  // Two stable consecutive off-target frames may show direction.
  const first = feed(session, target * 1.0148, 150);
  assert.equal(first.discarded, 'stabilizing');
  const second = feed(session, target * 1.0148, 200);
  assert.equal(second.direction, 'higher');
  assert.equal(second.state, LISTENING_STATES.ABOVE);
});

test('clipped signal requires a quiet reset and blocks the decaying tail', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  const clipped = feed(session, target, 50, { signal: { ok: false, reason: 'clipped' } });
  assert.equal(clipped.discarded, 'clipped');
  for (let t = 100; t <= 900; t += 50) {
    const tail = feed(session, target, t);
    assert.equal(tail.discarded, 'needs_quiet_reset');
  }
  assert.equal(session.snapshot().progress.tunedCount, 0);
  feed(session, null, 950, { signal: { ok: false, reason: 'silent' } });
  assert.equal(feed(session, null, 1150, { signal: { ok: false, reason: 'silent' } }).discarded, 'quiet_reset');
  assert.equal(feed(session, target, 1200).accepted, true);
  assert.equal(feed(session, target, 1700).completed, true);
});

test('mixed signal reason is rejected and needs quiet before fresh evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  const mixed = feed(session, target, 50, { signal: { ok: false, reason: 'mixed' } });
  assert.equal(mixed.discarded, 'mixed');
  assert.equal(feed(session, target, 100).discarded, 'needs_quiet_reset');
  assert.equal(session.snapshot().progress.tunedCount, 0);
});

test('same-pitch wrong-string limitation is visible: progress stays on selected unit only', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const correct = TARGETS['fixture.string.1'];
  assert.equal(feed(session, correct, 0).completed, false);
  assert.equal(feed(session, correct, 500).completed, true);
  assert.equal(session.snapshot().progress.tunedCount, 1);
  // Selecting string 3 (D4) while feeding C4 must not complete it or add progress.
  session.selectUnit('fixture.string.3');
  assert.equal(feed(session, correct, 600).completed, false);
  assert.equal(session.snapshot().progress.units.find((u) => u.unitId === 'fixture.string.3').status, UNIT_STATUS.NOT_STARTED);
  assert.equal(session.snapshot().progress.tunedCount, 1);
});

test('recheck all marks every unit as recheck and requires fresh evidence each', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  let t = 1000;
  for (const unitId of ['fixture.string.1', 'fixture.string.2', 'fixture.string.3', 'fixture.string.4']) {
    session.selectUnit(unitId);
    while (!feed(session, TARGETS[unitId], t).completed) t += 500;
    t += 100;
  }
  assert.equal(session.snapshot().progress.tunedCount, 4);
  const snapshot = session.recheckAll();
  assert.ok(snapshot.progress.units.every((unit) => unit.status === UNIT_STATUS.RECHECK));
  assert.equal(snapshot.progress.tunedCount, 0);
  session.selectUnit('fixture.string.4');
  const later = t + 1000;
  assert.equal(feed(session, TARGETS['fixture.string.4'], later).completed, false);
  assert.equal(feed(session, TARGETS['fixture.string.4'], later + 499).completed, false);
  assert.equal(feed(session, TARGETS['fixture.string.4'], later + 500).completed, true);
  assert.equal(session.snapshot().progress.tunedCount, 1);
  assert.equal(session.snapshot().progress.units.find((u) => u.unitId === 'fixture.string.1').status, UNIT_STATUS.RECHECK);
});

test('recheck unit marks only that unit and selected unit recheck clears pending', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  assert.equal(feed(session, target, 0).completed, false);
  assert.equal(feed(session, target, 500).completed, true);
  feed(session, target, 600);
  session.recheckUnit('fixture.string.4');
  assert.equal(session.snapshot().pendingMs, 0);
  assert.equal(session.snapshot().progress.units.find((u) => u.unitId === 'fixture.string.4').status, UNIT_STATUS.RECHECK);
  assert.equal(feed(session, target, 700).completed, false);
  assert.equal(feed(session, target, 1200).completed, true);
});

test('replaceRevision resets progress and invalidates stale target frames', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  feed(session, target, 0);
  feed(session, target, 500);
  const oldToken = session.targetRevisionToken;
  const next = revision();
  next.revision_id = 'fixture-preset-r2';
  session.replaceRevision(next);
  assert.equal(session.targetRevisionToken, oldToken + 1);
  assert.equal(session.snapshot().progress.tunedCount, 0);
  assert.equal(session.snapshot().state, LISTENING_STATES.IDLE);
  assert.equal(session.snapshot().selectedUnitId, 'fixture.string.1');
  const stale = session.handleFrame({
    detectedHz: target,
    clarity: 0.95,
    timestampMs: 600,
    targetRevision: oldToken,
    signal: { ok: true },
  });
  assert.equal(stale.discarded, 'stale_target');
});

test('interrupt pauses acceptance until listening restarts', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  session.interrupt();
  const paused = feed(session, target, 100);
  assert.equal(paused.accepted, false);
  assert.equal(paused.discarded, 'paused');
  session.startListening(200);
  assert.equal(feed(session, target, 200).accepted, true);
  assert.equal(feed(session, target, 700).completed, true);
});

test('idle session discards frames and unknown units fail closed', () => {
  const session = new TuningSession({ revision: revision() });
  const idle = feed(session, 440, 100);
  assert.equal(idle.discarded, 'not_listening');
  assert.throws(() => session.selectUnit('missing'), (error) => error.code === 'unknown_unit');
  assert.throws(() => session.recheckUnit('missing'), (error) => error.code === 'unknown_unit');
});
