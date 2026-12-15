import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  TuningSession,
  LISTENING_STATES,
  UNIT_STATUS,
  DEFAULT_SESSION_CONFIG,
} from '../../../theme/assets/js/tuner/tuning-session.js';

const fixtures = JSON.parse(readFileSync(fileURLToPath(new URL('../fixtures/tuner-tuning-cases.json', import.meta.url)), 'utf8'));
const shurProjection = JSON.parse(readFileSync(fileURLToPath(new URL('../fixtures/tuner-setar-shur-doo-sol-doo-doo-projection.json', import.meta.url)), 'utf8'));
const revision = () => JSON.parse(JSON.stringify(fixtures.validRevision));
const shurRevision = () => JSON.parse(JSON.stringify(shurProjection.modes[0].presets[0].revision));
const TARGETS = {
  'fixture.string.1': 261.6255653005986,
  'fixture.string.2': 195.9977179908746,
  'fixture.string.3': 293.6647679174076,
  'fixture.string.4': 440,
};
const VALID = { ok: true, rms: 0.05 };

function feed(session, hz, timestampMs, extra = {}) {
  return session.handleFrame({
    detectedHz: hz,
    clarity: 0.95,
    timestampMs,
    targetRevision: session.targetRevisionToken,
    signal: { ...VALID },
    ...extra,
  });
}

function quiet(session, timestampMs, rms = 0.001) {
  return session.handleFrame({
    detectedHz: null,
    clarity: 0,
    timestampMs,
    targetRevision: session.targetRevisionToken,
    signal: { ok: false, reason: 'silent', rms },
  });
}

function tuneWithPluck(session, unitId, hz, startMs) {
  session.selectUnit(unitId);
  quiet(session, startMs);
  let ts = startMs + 50;
  let result = null;
  for (let i = 0; i < 40; i += 1) {
    result = feed(session, hz, ts);
    if (result.completed) return { completedAt: ts, result };
    ts += 50;
  }
  throw new Error(`unit ${unitId} did not complete: ${JSON.stringify(result)}`);
}

test('realistic defaults require 50ms cadence, bounded gaps and minimum accepted frames', () => {
  assert.equal(DEFAULT_SESSION_CONFIG.maxEvidenceGapMs, 150);
  assert.equal(DEFAULT_SESSION_CONFIG.minEvidenceFrames, 4);
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  let result = feed(session, target, 0);
  assert.equal(result.accepted, true);
  assert.equal(result.completed, false);
  for (let ts = 50; ts < 500; ts += 50) {
    result = feed(session, target, ts);
    assert.equal(result.completed, false);
  }
  result = feed(session, target, 500);
  assert.equal(result.completed, true);
  assert.equal(result.unitId, 'fixture.string.1');
  assert.ok(result.frames >= 4);
  assert.equal(session.snapshot().progress.tunedCount, 1);
  assert.equal(session.snapshot().progress.units.find((unit) => unit.unitId === 'fixture.string.1').status, UNIT_STATUS.TUNED);
  // Continued in-tolerance listening does not emit duplicate completion events.
  assert.equal(feed(session, target, 550).completed, false);
  let again = null;
  for (let ts = 600; ts <= 1100; ts += 50) {
    again = feed(session, target, ts);
    if (again.alreadyTuned === true) break;
  }
  assert.equal(again.accepted, true);
  assert.equal(again.completed, false);
  assert.equal(again.alreadyTuned, true);
});

test('two frames separated by a 600ms gap never complete with default cadence config', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  assert.equal(feed(session, target, 0).accepted, true);
  const gap = feed(session, target, 600);
  assert.equal(gap.accepted, true);
  assert.equal(gap.completed, false);
  assert.equal(gap.frames, 1);
  assert.equal(gap.stableMs, 0);
  assert.equal(session.snapshot().progress.tunedCount, 0);
});

test('pending evidence beyond the gap limit restarts and requires the minimum frame count', () => {
  const session = new TuningSession({
    revision: revision(),
    config: { maxEvidenceGapMs: 200, requiredStableMs: 100, minEvidenceFrames: 4 },
  });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  assert.equal(feed(session, target, 0).accepted, true);
  // A 250 ms gap exceeds maxEvidenceGapMs and starts a fresh window.
  const afterGap = feed(session, target, 250);
  assert.equal(afterGap.accepted, true);
  assert.equal(afterGap.frames, 1);
  assert.equal(feed(session, target, 300).completed, false);
  const third = feed(session, target, 350);
  assert.equal(third.completed, false);
  assert.equal(third.frames, 3);
  // Three accepted frames already cover 100 ms elapsed but are below the
  // minimum accepted frame count; the fourth frame completes.
  const fourth = feed(session, target, 400);
  assert.equal(fourth.completed, true);
  assert.equal(fourth.frames, 4);
});

test('repeated and non-monotonic timestamps reset pending evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS[session.selectedUnitId];
  feed(session, target, 0);
  feed(session, target, 50);
  const repeated = feed(session, target, 50);
  assert.equal(repeated.discarded, 'repeated_timestamp');
  assert.equal(session.snapshot().pendingMs, 0);
  feed(session, target, 100);
  const backwards = feed(session, target, 75);
  assert.equal(backwards.discarded, 'non_monotonic_timestamp');
  assert.equal(session.snapshot().pendingMs, 0);
  let ts = 150;
  let completed = false;
  for (let i = 0; i < 20 && !completed; i += 1) {
    completed = feed(session, target, ts).completed;
    ts += 50;
  }
  assert.equal(completed, true);
});

test('direction feedback reports lower/higher without completing and resets pending evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  quiet(session, 0);
  const target = TARGETS['fixture.string.4'];
  feed(session, target, 50);
  feed(session, target, 100);
  const low = feed(session, target * 0.99, 150);
  assert.equal(low.accepted, false);
  assert.equal(low.state, LISTENING_STATES.BELOW);
  assert.equal(low.direction, 'lower');
  assert.ok(low.deltaCents < 0);
  assert.equal(session.snapshot().pendingMs, 0);
  // A jump from below to above resets the stable-pitch run; one frame is
  // 'stabilizing' and the second consecutive above frame reports direction.
  const highBoot = feed(session, target * 1.012, 200);
  assert.equal(highBoot.discarded, 'stabilizing');
  assert.equal(highBoot.direction, undefined);
  const high = feed(session, target * 1.012, 250);
  assert.equal(high.state, LISTENING_STATES.ABOVE);
  assert.equal(high.direction, 'higher');
  assert.ok(high.deltaCents > 0);
  // Prior evidence did not accumulate; must start a fresh window.
  assert.equal(feed(session, target, 300).completed, false);
  let ts = 350;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, target, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
  assert.equal(result.unitId, 'fixture.string.4');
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
    signal: { ...VALID },
  });
  assert.equal(stale.accepted, false);
  assert.equal(stale.discarded, 'stale_target');
  // New selection is A4; stale C4 evidence must not complete the new string.
  assert.equal(session.snapshot().progress.tunedCount, 0);
  quiet(session, 120);
  const right = feed(session, TARGETS['fixture.string.4'], 170);
  assert.equal(right.accepted, true);
  const tuned = tuneWithPluck(session, 'fixture.string.4', TARGETS['fixture.string.4'], 800);
  assert.ok(tuned.completedAt > 1200);
});

test('evidence never carries across strings and requires fresh onset after unit change', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  quiet(session, 0);
  feed(session, TARGETS['fixture.string.1'], 50);
  feed(session, TARGETS['fixture.string.1'], 100);
  feed(session, TARGETS['fixture.string.1'], 150);
  session.selectUnit('fixture.string.3');
  assert.equal(session.snapshot().pendingMs, 0);
  // Continuous ringing tone cannot seed new string evidence without a
  // quiet gap or an RMS rise (fresh onset).
  const blocked = feed(session, TARGETS['fixture.string.3'], 200);
  assert.equal(blocked.accepted, false);
  assert.equal(blocked.discarded, 'fresh_onset_required');
  assert.equal(session.snapshot().pendingMs, 0);
  quiet(session, 250);
  const tuned = tuneWithPluck(session, 'fixture.string.3', TARGETS['fixture.string.3'], 300);
  assert.ok(tuned.completedAt >= 800);
});

test('steady tone present before the first frame after changing strings cannot complete tuning without a fresh onset', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  // Change strings before any audio frame has ever been observed.
  session.selectUnit('fixture.string.3');
  const target = TARGETS['fixture.string.3'];
  let result = null;
  for (let ts = 0; ts <= 700; ts += 50) {
    result = feed(session, target, ts);
    assert.equal(result.completed, false, `steady tone must not complete at ${ts}ms`);
    assert.equal(result.accepted, false);
    assert.equal(result.discarded, 'fresh_onset_required');
  }
  assert.equal(session.snapshot().progress.tunedCount, 0);
  // A quiet gap followed by a fresh pluck can tune the newly selected string.
  quiet(session, 750);
  result = null;
  for (let ts = 800; ts <= 1400; ts += 50) {
    result = feed(session, target, ts);
    if (result.completed) break;
  }
  assert.equal(result.completed, true);
  assert.equal(result.unitId, 'fixture.string.3');
  assert.equal(session.snapshot().progress.tunedCount, 1);
});

test('steady tone present before the first frame after Recheck all cannot complete tuning without a fresh onset', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  // Press Recheck before any audio frame has ever been observed.
  session.recheckAll();
  const target = TARGETS[session.selectedUnitId];
  let result = null;
  for (let ts = 0; ts <= 700; ts += 50) {
    result = feed(session, target, ts);
    assert.equal(result.completed, false, `steady tone must not complete after recheck at ${ts}ms`);
    assert.equal(result.accepted, false);
    assert.equal(result.discarded, 'fresh_onset_required');
  }
  assert.equal(session.snapshot().progress.tunedCount, 0);
  // A quiet gap followed by a fresh pluck satisfies the recheck.
  quiet(session, 750);
  result = null;
  for (let ts = 800; ts <= 1400; ts += 50) {
    result = feed(session, target, ts);
    if (result.completed) break;
  }
  assert.equal(result.completed, true);
  assert.equal(session.snapshot().progress.tunedCount, 1);
});

test('steady tone present before the first frame after rechecking the selected unit cannot complete tuning', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  session.recheckUnit('fixture.string.1');
  const target = TARGETS['fixture.string.1'];
  for (let ts = 0; ts <= 600; ts += 50) {
    assert.equal(feed(session, target, ts).discarded, 'fresh_onset_required');
  }
  assert.equal(session.snapshot().progress.tunedCount, 0);
  quiet(session, 650);
  let result = null;
  for (let ts = 700; ts <= 1300; ts += 50) {
    result = feed(session, target, ts);
    if (result.completed) break;
  }
  assert.equal(result.completed, true);
});

test('fresh onset may also be proven by an RMS rise after target change', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  quiet(session, 0);
  feed(session, TARGETS['fixture.string.1'], 50, { signal: { ok: true, rms: 0.02 } });
  session.selectUnit('fixture.string.2');
  // Same-level ongoing tone is blocked.
  assert.equal(
    feed(session, TARGETS['fixture.string.2'], 100, { signal: { ok: true, rms: 0.02 } }).discarded,
    'fresh_onset_required',
  );
  // A new pluck raises RMS by at least the configured ratio and absolute delta.
  const onset = feed(session, TARGETS['fixture.string.2'], 150, { signal: { ok: true, rms: 0.04 } });
  assert.equal(onset.accepted, true);
  assert.equal(onset.completed, false);
});

test('playback suppresses feedback and requires fresh onset after settling', () => {
  const session = new TuningSession({ revision: revision(), config: { settlingMs: 300 } });
  session.startListening(0);
  quiet(session, 0);
  const target = TARGETS[session.selectedUnitId];
  feed(session, target, 50);
  feed(session, target, 100);
  session.setPlaybackActive(true, 150);
  const during = feed(session, target, 200);
  assert.equal(during.accepted, false);
  assert.equal(during.discarded, 'playback_suppressed');
  assert.equal(session.snapshot().pendingMs, 0);
  session.setPlaybackActive(false, 300);
  const settling = feed(session, target, 400);
  assert.equal(settling.discarded, 'settling');
  // Reference completion requires fresh onset evidence after settling.
  const ringing = feed(session, target, 650);
  assert.equal(ringing.discarded, 'fresh_onset_required');
  quiet(session, 700);
  let ts = 750;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, target, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
});

test('restart during settling listens again rather than remaining idle', () => {
  const session = new TuningSession({ revision: revision() });
  const target = TARGETS[session.selectedUnitId];
  session.startListening(0);
  session.setPlaybackActive(true, 10);
  session.setPlaybackActive(false, 20);
  session.stopListening();
  assert.equal(session.snapshot().state, LISTENING_STATES.IDLE);
  session.startListening(50);
  assert.equal(session.snapshot().state, LISTENING_STATES.LISTENING);
  const result = feed(session, target, 500);
  assert.equal(result.accepted, true);
  assert.notEqual(result.discarded, 'not_listening');
});

test('reference-only playback while idle does not start a live listening session', () => {
  const session = new TuningSession({ revision: revision() });
  session.setPlaybackActive(true, 10);
  assert.equal(session.snapshot().state, LISTENING_STATES.IDLE);
  assert.equal(feed(session, 440, 20).discarded, 'not_listening');
  session.setPlaybackActive(false, 30);
  assert.equal(session.snapshot().state, LISTENING_STATES.IDLE);
  assert.equal(feed(session, 440, 500).discarded, 'not_listening');
});

test('measured out-of-range frequencies never produce direction or completion', () => {
  const boundsRevision = revision();
  boundsRevision.approved_max_hz = 442;
  const session = new TuningSession({ revision: boundsRevision });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  quiet(session, 0);
  const tooHigh = feed(session, 466.16, 50);
  assert.equal(tooHigh.state, LISTENING_STATES.OUT_OF_RANGE);
  assert.equal(tooHigh.discarded, 'out_of_range');
  assert.equal(tooHigh.direction, undefined);
  assert.equal(tooHigh.completed, false);
  assert.equal(tooHigh.minHz, 100);
  assert.equal(tooHigh.maxHz, 442);
  // Even sustained out-of-range readings never complete.
  for (let ts = 100; ts <= 700; ts += 50) {
    const frame = feed(session, 466.16, ts);
    assert.equal(frame.discarded, 'out_of_range');
    assert.equal(frame.completed, false);
  }
  assert.equal(session.snapshot().progress.tunedCount, 0);
  // Inside the approved range, normal directional feedback works.
  const above = feed(session, 442, 750);
  assert.equal(above.state, LISTENING_STATES.LISTENING);
  assert.equal(above.discarded, 'stabilizing');
  const above2 = feed(session, 442, 800);
  assert.equal(above2.state, LISTENING_STATES.ABOVE);
  assert.equal(above2.direction, 'higher');
});

test('optional tighter unit bounds fail closed outside their approved range', () => {
  const bounded = revision();
  bounded.units[3].min_hz = 400;
  bounded.units[3].max_hz = 450;
  const session = new TuningSession({ revision: bounded });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  quiet(session, 0);
  const out = feed(session, 399.5, 50);
  assert.equal(out.discarded, 'out_of_range');
  assert.equal(out.state, LISTENING_STATES.OUT_OF_RANGE);
  assert.equal(out.minHz, 400);
  assert.equal(out.maxHz, 450);
  assert.equal(out.direction, undefined);
  // Boundary value is inside the bounds and can produce direction (outside
  // the 5 cent tolerance but within the 400-450 Hz measured range).
  feed(session, 449, 100);
  const inside = feed(session, 449, 150);
  assert.equal(inside.direction, 'higher');
  assert.equal(inside.targetHz, 440);
});

test('signal failures, low clarity and implausible pitch are unreliable and reset evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  quiet(session, 0);
  const target = TARGETS[session.selectedUnitId];
  feed(session, target, 50);
  const weak = feed(session, target, 100, { signal: { ok: false, reason: 'weak' } });
  assert.equal(weak.accepted, false);
  assert.equal(weak.discarded, 'weak');
  assert.equal(weak.state, LISTENING_STATES.UNRELIABLE);
  assert.equal(session.snapshot().pendingMs, 0);

  feed(session, target, 150);
  const unclear = feed(session, target, 250, { clarity: 0.2 });
  assert.equal(unclear.discarded, 'unreliable_pitch');
  assert.equal(session.snapshot().pendingMs, 0);

  feed(session, target, 300);
  const octaveError = feed(session, target * 2, 350);
  assert.equal(octaveError.accepted, false);
  assert.equal(octaveError.discarded, 'octave_ambiguity');
  assert.equal(session.snapshot().progress.tunedCount, 0);

  // Octave ambiguity requires a quiet reset before any fresh evidence.
  const blocked = feed(session, target, 400, { clarity: 0.99 });
  assert.equal(blocked.discarded, 'needs_quiet_reset');
  const quietStart = quiet(session, 450);
  assert.equal(quietStart.accepted, false);
  const quietReset = quiet(session, 650);
  assert.equal(quietReset.discarded, 'quiet_reset');
  const noPitch = feed(session, null, 700);
  assert.equal(noPitch.discarded, 'unreliable_pitch');
  // Fresh clean evidence after quiet reset can progress again.
  quiet(session, 750);
  let ts = 800;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, target, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
});

test('transient single-frame pitch cannot claim a direction', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  quiet(session, 0);
  const target = TARGETS['fixture.string.4'];
  const burst = feed(session, target * 1.0148, 50); // ~+25 cents
  assert.equal(burst.accepted, false);
  assert.equal(burst.discarded, 'stabilizing');
  assert.equal(burst.direction, undefined);
  const silence = quiet(session, 100);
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
  quiet(session, 0);
  const target = TARGETS['fixture.string.4'];
  const clipped = feed(session, target, 50, { signal: { ok: false, reason: 'clipped' } });
  assert.equal(clipped.discarded, 'clipped');
  for (let t = 100; t <= 900; t += 50) {
    const tail = feed(session, target, t);
    assert.equal(tail.discarded, 'needs_quiet_reset');
  }
  assert.equal(session.snapshot().progress.tunedCount, 0);
  quiet(session, 950);
  assert.equal(quiet(session, 1150).discarded, 'quiet_reset');
  quiet(session, 1200);
  let ts = 1250;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, target, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
});

test('mixed signal reason is rejected and needs quiet before fresh evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  quiet(session, 0);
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
  const first = tuneWithPluck(session, 'fixture.string.1', correct, 0);
  assert.ok(first.completedAt > 0);
  assert.equal(session.snapshot().progress.tunedCount, 1);
  // Selecting string 3 (D4) while feeding C4 must not complete it or add progress.
  session.selectUnit('fixture.string.3');
  quiet(session, 1000);
  for (let i = 0; i < 15; i += 1) {
    const result = feed(session, correct, 1050 + i * 50);
    assert.equal(result.completed, false);
  }
  assert.equal(session.snapshot().progress.units.find((u) => u.unitId === 'fixture.string.3').status, UNIT_STATUS.NOT_STARTED);
  assert.equal(session.snapshot().progress.tunedCount, 1);
});

test('recheck all marks every unit as recheck and requires fresh evidence each', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  let t = 100;
  for (const unitId of ['fixture.string.1', 'fixture.string.2', 'fixture.string.3', 'fixture.string.4']) {
    const tuned = tuneWithPluck(session, unitId, TARGETS[unitId], t);
    t = tuned.completedAt + 100;
  }
  assert.equal(session.snapshot().progress.tunedCount, 4);
  const snapshot = session.recheckAll();
  assert.ok(snapshot.progress.units.every((unit) => unit.status === UNIT_STATUS.RECHECK));
  assert.equal(snapshot.progress.tunedCount, 0);
  session.selectUnit('fixture.string.4');
  const later = t + 1000;
  // Already-ringing tone cannot satisfy the recheck.
  const blocked = feed(session, TARGETS['fixture.string.4'], later);
  assert.equal(blocked.discarded, 'fresh_onset_required');
  assert.equal(blocked.completed, false);
  quiet(session, later + 50);
  let ts = later + 100;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, TARGETS['fixture.string.4'], ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
  assert.equal(session.snapshot().progress.tunedCount, 1);
  assert.equal(session.snapshot().progress.units.find((u) => u.unitId === 'fixture.string.1').status, UNIT_STATUS.RECHECK);
});

test('recheck unit marks only that unit and selected unit recheck requires fresh onset', () => {
  const session = new TuningSession({ revision: revision() });
  session.selectUnit('fixture.string.4');
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  const tuned = tuneWithPluck(session, 'fixture.string.4', target, 0);
  feed(session, target, tuned.completedAt + 50);
  session.recheckUnit('fixture.string.4');
  assert.equal(session.snapshot().pendingMs, 0);
  assert.equal(session.snapshot().progress.units.find((u) => u.unitId === 'fixture.string.4').status, UNIT_STATUS.RECHECK);
  // Ongoing tone is blocked; fresh onset after a quiet frame completes.
  assert.equal(feed(session, target, tuned.completedAt + 100).discarded, 'fresh_onset_required');
  quiet(session, tuned.completedAt + 150);
  let ts = tuned.completedAt + 200;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, target, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
});

test('replaceRevision resets progress, supports an explicit selected unit, and rejects stale frames', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  const target = TARGETS['fixture.string.4'];
  quiet(session, 0);
  session.selectUnit('fixture.string.4');
  quiet(session, 50);
  feed(session, target, 100);
  feed(session, target, 600);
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
    timestampMs: 700,
    targetRevision: oldToken,
    signal: { ...VALID },
  });
  assert.equal(stale.discarded, 'stale_target');
  const second = revision();
  second.revision_id = 'fixture-preset-r3';
  const replaced = session.replaceRevision(second, { selectedUnitId: 'fixture.string.3' });
  assert.equal(replaced.selectedUnitId, 'fixture.string.3');
  assert.equal(replaced.progress.tunedCount, 0);
  assert.equal(replaced.selectedUnit.unitId, 'fixture.string.3');
  assert.throws(() => session.replaceRevision(second, { selectedUnitId: 'missing' }), (error) => error.code === 'unknown_unit');
});

test('interrupt pauses acceptance until listening restarts with fresh evidence', () => {
  const session = new TuningSession({ revision: revision() });
  session.startListening(0);
  quiet(session, 0);
  const target = TARGETS[session.selectedUnitId];
  feed(session, target, 50);
  session.interrupt();
  const paused = feed(session, target, 100);
  assert.equal(paused.accepted, false);
  assert.equal(paused.discarded, 'paused');
  session.startListening(200);
  // Restart also requires fresh onset if a previous tone was observed.
  const ongoing = feed(session, target, 250);
  assert.equal(ongoing.discarded, 'fresh_onset_required');
  quiet(session, 300);
  let ts = 350;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, target, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
});

test('unison C3 strings 3 and 4 stay separately selectable with independent progress by learner selection', () => {
  const c3 = 130.8127826502993;
  const session = new TuningSession({ revision: shurRevision() });
  session.startListening(0);
  const first = tuneWithPluck(session, 'setar-string-3', c3, 0);
  assert.ok(first.completedAt > 0);
  assert.equal(first.result.unitId, 'setar-string-3');
  let snap = session.snapshot();
  assert.equal(snap.progress.tunedCount, 1);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-3').status, UNIT_STATUS.TUNED);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-4').status, UNIT_STATUS.NOT_STARTED);

  // Selecting the other unison string changes the target revision token and
  // uses that selection, not pitch identity, for progress.
  const beforeSelect = session.targetRevisionToken;
  session.selectUnit('setar-string-4');
  assert.ok(session.targetRevisionToken > beforeSelect);
  const t0 = first.completedAt + 100;
  const steady = feed(session, c3, t0);
  assert.equal(steady.discarded, 'fresh_onset_required');
  assert.equal(session.snapshot().progress.units.find((unit) => unit.unitId === 'setar-string-4').status, UNIT_STATUS.NOT_STARTED);
  quiet(session, t0 + 50);
  let ts = t0 + 100;
  let result = null;
  for (let i = 0; i < 20; i += 1) {
    result = feed(session, c3, ts);
    if (result.completed) break;
    ts += 50;
  }
  assert.equal(result.completed, true);
  assert.equal(result.unitId, 'setar-string-4');
  snap = session.snapshot();
  assert.equal(snap.progress.tunedCount, 2);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-3').status, UNIT_STATUS.TUNED);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-4').status, UNIT_STATUS.TUNED);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-1').status, UNIT_STATUS.NOT_STARTED);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-2').status, UNIT_STATUS.NOT_STARTED);

  // Rechecking one unison string leaves the other tuned and requires fresh
  // evidence for the selected one only.
  session.recheckUnit('setar-string-3');
  snap = session.snapshot();
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-3').status, UNIT_STATUS.RECHECK);
  assert.equal(snap.progress.units.find((unit) => unit.unitId === 'setar-string-4').status, UNIT_STATUS.TUNED);
  assert.equal(snap.progress.tunedCount, 1);
  const retuned = tuneWithPluck(session, 'setar-string-3', c3, ts + 200);
  assert.ok(retuned.completedAt > 0);
  assert.equal(retuned.result.unitId, 'setar-string-3');
  assert.equal(session.snapshot().progress.units.find((unit) => unit.unitId === 'setar-string-4').status, UNIT_STATUS.TUNED);
});

test('idle session discards frames and unknown units fail closed', () => {
  const session = new TuningSession({ revision: revision() });
  const idle = feed(session, 440, 100);
  assert.equal(idle.discarded, 'not_listening');
  assert.throws(() => session.selectUnit('missing'), (error) => error.code === 'unknown_unit');
  assert.throws(() => session.recheckUnit('missing'), (error) => error.code === 'unknown_unit');
});
