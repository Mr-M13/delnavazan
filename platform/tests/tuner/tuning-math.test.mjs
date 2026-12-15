import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  deltaCents,
  semitoneIndex,
  targetHz,
  validatePresetRevision,
  persianNoteLabel,
  TuningValidationError,
} from '../../../theme/assets/js/tuner/tuning-math.js';

const fixturePath = fileURLToPath(new URL('../fixtures/tuner-tuning-cases.json', import.meta.url));
const fixtures = JSON.parse(readFileSync(fixturePath, 'utf8'));

test('semitone index keeps A4 = 69 and octave direction', () => {
  assert.equal(semitoneIndex('A', 4), 69);
  assert.equal(semitoneIndex('A', 5), 81);
  assert.equal(semitoneIndex('A', 3), 57);
  assert.equal(semitoneIndex('C', 4), 60);
  assert.equal(semitoneIndex('C', -1), 0);
  assert.throws(() => semitoneIndex('H', 4), (error) => error.code === 'invalid_note');
  assert.throws(() => semitoneIndex('A', 10), (error) => error.code === 'invalid_octave');
});

test('resolved target frequencies match shared fixtures', () => {
  for (const item of fixtures.targetCases) {
    const actual = targetHz(item.target);
    assert.ok(Number.isFinite(actual) && actual > 0, item.name);
    const tolerance = Math.max(1e-7, Math.abs(item.expected_hz) * 1e-9);
    assert.ok(Math.abs(actual - item.expected_hz) <= tolerance, `${item.name}: ${actual} vs ${item.expected_hz}`);
  }
});

test('invalid targets fail closed with explicit codes', () => {
  for (const item of fixtures.invalidTargets) {
    assert.throws(
      () => targetHz(item.target),
      (error) => error.code === item.expected_code,
      `${item.name} expected ${item.expected_code}`,
    );
  }
});

test('delta cents sign, octave and precision match shared fixtures', () => {
  for (const item of fixtures.centCases) {
    const actual = deltaCents(item.detected_hz, item.target_hz);
    assert.ok(Math.abs(actual - item.expected_cents) < 1e-9, `${item.name}: ${actual}`);
  }
  assert.ok(deltaCents(439, 440) < 0);
  assert.ok(deltaCents(441, 440) > 0);
  assert.throws(() => deltaCents(0, 440), (error) => error.code === 'invalid_frequency');
  assert.throws(() => deltaCents(440, NaN), (error) => error.code === 'invalid_frequency');
});

test('Persian fixed-do note labels match shared fixtures', () => {
  for (const item of fixtures.noteLabelCases) {
    assert.equal(persianNoteLabel(item.target), item.expected_label, item.name);
  }
});

test('explicit target Hz takes precedence over note and accidental validation remains active', () => {
  assert.equal(targetHz({ base_note: 'C', octave: 4, accidental: 'sori', target_hz: 250 }), 250);
  assert.throws(
    () => targetHz({ base_note: 'C', octave: 4, accidental: 'quarter', target_hz: 250 }),
    (error) => error.code === 'invalid_accidental',
  );
  assert.throws(
    () => targetHz({ base_note: 'C', octave: 4, accidental: 'natural', target_hz: 250, offset_cents: Infinity }),
    (error) => error.code === 'non_finite_offset',
  );
});

test('valid fixture revision resolves one target per unit', () => {
  const resolved = validatePresetRevision(fixtures.validRevision);
  assert.deepEqual(Object.keys(resolved), ['fixture.string.1', 'fixture.string.2', 'fixture.string.3', 'fixture.string.4']);
  assert.ok(Math.abs(resolved['fixture.string.1'] - 261.6255653005986) < 1e-9);
  assert.ok(Math.abs(resolved['fixture.string.2'] - 195.9977179908746) < 1e-9);
  assert.ok(Math.abs(resolved['fixture.string.3'] - 293.6647679174076) < 1e-9);
  assert.ok(Math.abs(resolved['fixture.string.4'] - 440) < 1e-9);
});

test('invalid revisions fail closed before exposure', () => {
  const base = () => JSON.parse(JSON.stringify(fixtures.validRevision));
  assert.throws(() => validatePresetRevision({ ...base(), units: base().units.slice(0, 3) }), (error) => error.code === 'unit_coverage_mismatch');
  const duplicates = base();
  duplicates.units[1].unit_id = duplicates.units[0].unit_id;
  assert.throws(() => validatePresetRevision(duplicates), (error) => error.code === 'duplicate_unit_id');
  const unapproved = base();
  unapproved.units[0].target.teacher_approved = false;
  assert.throws(() => validatePresetRevision(unapproved), (error) => error.code === 'target_not_teacher_approved');
  const badTolerance = base();
  badTolerance.units[0].tolerance_cents = 10;
  assert.throws(() => validatePresetRevision(badTolerance), (error) => error.code === 'tolerance_not_allowed');
  const outOfRange = base();
  outOfRange.units[0].target = { base_note: 'C', octave: 2, accidental: 'natural', teacher_approved: true };
  assert.throws(() => validatePresetRevision(outOfRange), (error) => error.code === 'target_outside_approved_range');
  const missingMode = base();
  delete missingMode.mode_id;
  assert.throws(() => validatePresetRevision(missingMode), (error) => error.code === 'revision_missing_mode_id');
  const extraUnit = base();
  extraUnit.units.push({ ...base().units[0], unit_id: 'fixture.string.5', peg_id: 'fixture.peg.5' });
  assert.throws(() => validatePresetRevision(extraUnit), (error) => error.code === 'unit_coverage_mismatch');
  const missingPeg = base();
  delete missingPeg.units[0].peg_id;
  assert.throws(() => validatePresetRevision(missingPeg), (error) => error.code === 'unit_missing_peg_id');
});

test('optional tighter unit frequency bounds are validated inside the approved range', () => {
  const base = () => JSON.parse(JSON.stringify(fixtures.validRevision));
  const bounded = base();
  bounded.units[3].min_hz = 400;
  bounded.units[3].max_hz = 450;
  const resolved = validatePresetRevision(bounded);
  assert.equal(resolved['fixture.string.4'], 440);
  const badRange = base();
  badRange.units[3].min_hz = 450;
  badRange.units[3].max_hz = 400;
  assert.throws(() => validatePresetRevision(badRange), (error) => error.code === 'invalid_unit_frequency_range');
  const zeroRange = base();
  zeroRange.units[3].min_hz = 0;
  assert.throws(() => validatePresetRevision(zeroRange), (error) => error.code === 'invalid_unit_frequency_range');
  const outside = base();
  outside.units[3].min_hz = 50;
  outside.units[3].max_hz = 450;
  assert.throws(() => validatePresetRevision(outside), (error) => error.code === 'unit_range_outside_approved_range');
  const excludesTarget = base();
  excludesTarget.units[3].min_hz = 500;
  excludesTarget.units[3].max_hz = 600;
  assert.throws(() => validatePresetRevision(excludesTarget), (error) => error.code === 'target_outside_approved_range');
});
