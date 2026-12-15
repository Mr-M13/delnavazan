import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  createPilotModel,
  formatNumericReading,
  formatProgressFa,
  noteLabelFa,
  octaveForHz,
  toPersianDigits,
  validateCatalogueProjection,
  PilotModelError,
} from '../../../theme/assets/js/tuner/pilot-model.js';

const projectionPath = fileURLToPath(new URL('../fixtures/tuner-setar-pilot-projection.json', import.meta.url));
const projection = JSON.parse(readFileSync(projectionPath, 'utf8'));
const shurProjection = JSON.parse(readFileSync(fileURLToPath(new URL('../fixtures/tuner-setar-shur-doo-sol-doo-doo-projection.json', import.meta.url)), 'utf8'));
const clone = () => JSON.parse(JSON.stringify(projection));

test('Persian fixed-do note labels include written accidentals and بکار', () => {
  assert.equal(noteLabelFa({ base_note: 'C', octave: 4, accidental: 'natural' }), 'دو بکار');
  assert.equal(noteLabelFa({ base_note: 'D', octave: 4, accidental: 'sharp' }), 'ر دیز');
  assert.equal(noteLabelFa({ base_note: 'E', octave: 4, accidental: 'flat' }), 'می بمل');
  assert.equal(noteLabelFa({ base_note: 'F', octave: 4, accidental: 'koron', offset_cents: -30 }), 'فا کرن');
  assert.equal(noteLabelFa({ base_note: 'G', octave: 3, accidental: 'sori', offset_cents: 25 }), 'سل سری');
  assert.equal(noteLabelFa({ base_note: 'A', octave: 4, accidental: 'natural' }), 'لا بکار');
  assert.equal(noteLabelFa({ base_note: 'B', octave: 4, accidental: 'natural' }), 'سی بکار');
});

test('Persian progress digits and isolated numeric formatting', () => {
  assert.equal(toPersianDigits(2049), '۲۰۴۹');
  assert.equal(formatProgressFa(0, 4), '۰ از ۴ سیم کوک شده');
  assert.equal(formatProgressFa(2, 4), '۲ از ۴ سیم کوک شده');
  assert.equal(formatNumericReading(261.625565, 2), '261.63');
  assert.equal(formatNumericReading(-0.0001, 2), '0.00');
  assert.equal(formatNumericReading(NaN, 2), '—');
  assert.equal(octaveForHz(440), 4);
  assert.equal(octaveForHz(261.625565), 4);
  assert.equal(octaveForHz(0), null);
});

test('validated projection keeps modes and presets separate with four mapped units', () => {
  const model = createPilotModel(projection);
  const snapshot = model.snapshot();
  assert.equal(snapshot.instrument.preselected, true);
  assert.equal(snapshot.instrument.variantId, 'fixture-setar-four-string');
  assert.deepEqual(snapshot.modes.map((mode) => mode.modeId), ['fixture-dastgah-shur', 'fixture-dastgah-mahur']);
  assert.equal(snapshot.selectedModeId, 'fixture-dastgah-shur');
  assert.equal(snapshot.selectedPresetId, 'fixture-shur-standard');
  assert.equal(snapshot.selectedRevisionId, 'fixture-shur-standard-r1');
  assert.equal(snapshot.units.length, 4);
  assert.deepEqual(snapshot.units.map((unit) => [unit.unitId, unit.pegId]), [
    ['setar-string-4', 'setar-peg-4'],
    ['setar-string-3', 'setar-peg-3'],
    ['setar-string-2', 'setar-peg-2'],
    ['setar-string-1', 'setar-peg-1'],
  ]);
  assert.equal(snapshot.selectedUnitId, 'setar-string-4');
  assert.equal(snapshot.selectedUnit.noteLabelFa, 'دو بکار');
  assert.ok(Math.abs(snapshot.selectedUnit.targetHz - 261.6255653005986) < 1e-9);
  assert.deepEqual(snapshot.presets.map((preset) => preset.presetId), ['fixture-shur-standard', 'fixture-shur-koron']);
});

test('Shur دو، سل، دو، دو preset keeps four physical strings and two separate C3 units', () => {
  const model = createPilotModel(shurProjection);
  const snapshot = model.snapshot();
  assert.equal(snapshot.instrument.variantId, 'setar-four-string');
  assert.equal(snapshot.selectedModeId, 'dastgah-shur');
  assert.equal(snapshot.selectedPresetId, 'shur-doo-sol-doo-doo');
  assert.equal(snapshot.selectedRevisionId, 'shur-doo-sol-doo-doo-r1');
  assert.equal(snapshot.presets[0].nameFa, 'شور ـ دو، سل، دو، دو');
  assert.deepEqual(snapshot.units.map((unit) => [unit.unitId, unit.pegId, unit.displayLabel, unit.noteLabelFa]), [
    ['setar-string-1', 'setar-peg-1', 'سیم سفید', 'دو بکار'],
    ['setar-string-2', 'setar-peg-2', 'سیم زرد', 'سل بکار'],
    ['setar-string-3', 'setar-peg-3', 'سیم مشتاق', 'دو بکار'],
    ['setar-string-4', 'setar-peg-4', 'سیم بم', 'دو بکار'],
  ]);
  assert.ok(Math.abs(snapshot.units[0].targetHz - 261.6255653005986) < 1e-9);
  assert.ok(Math.abs(snapshot.units[1].targetHz - 195.99771799087463) < 1e-9);
  assert.ok(Math.abs(snapshot.units[2].targetHz - 130.8127826502993) < 1e-9);
  assert.equal(snapshot.units[2].targetHz, snapshot.units[3].targetHz);
  assert.notEqual(snapshot.units[2].unitId, snapshot.units[3].unitId);
  assert.notEqual(snapshot.units[2].pegId, snapshot.units[3].pegId);
  const third = model.selectUnit('setar-string-3');
  assert.equal(third.selectedUnitId, 'setar-string-3');
  assert.equal(third.selectedUnit.pegId, 'setar-peg-3');
  const fourth = model.selectUnit('setar-string-4');
  assert.equal(fourth.selectedUnitId, 'setar-string-4');
  assert.equal(fourth.selectedUnit.pegId, 'setar-peg-4');
  assert.equal(fourth.selectedUnit.targetHz, 130.8127826502993);
});

test('incompatible mode clears the selected preset and requires an explicit new choice', () => {
  const model = createPilotModel(projection);
  const switched = model.selectMode('fixture-dastgah-mahur');
  assert.equal(switched.presetCleared, true);
  assert.equal(switched.selectedModeId, 'fixture-dastgah-mahur');
  assert.equal(switched.selectedPresetId, null);
  assert.equal(switched.requiresExplicitPreset, true);
  assert.equal(switched.selectedUnit, null);
  assert.deepEqual(switched.presets.map((preset) => preset.presetId), ['fixture-mahur-standard']);
  assert.throws(() => model.selectUnit('setar-string-1'), (error) => error instanceof PilotModelError && error.code === 'preset_not_selected');
  assert.throws(() => model.selectPreset('fixture-shur-standard'), (error) => error instanceof PilotModelError && error.code === 'incompatible_preset');
  const selected = model.selectPreset('fixture-mahur-standard');
  assert.equal(selected.requiresExplicitPreset, false);
  assert.equal(selected.selectedPresetId, 'fixture-mahur-standard');
  assert.equal(selected.units[2].noteLabelFa, 'ر دیز');
  const unit = model.selectUnit('setar-string-2');
  assert.equal(unit.selectedUnitId, 'setar-string-2');
  assert.equal(unit.selectedUnit.pegId, 'setar-peg-2');
  assert.equal(unit.selectedUnit.noteLabelFa, 'ر دیز');
});

test('staying in the same mode keeps the selected preset', () => {
  const model = createPilotModel(projection);
  const result = model.selectMode('fixture-dastgah-shur');
  assert.equal(result.presetCleared, false);
  assert.equal(result.selectedPresetId, 'fixture-shur-standard');
  assert.equal(result.requiresExplicitPreset, false);
});

test('server and browser frequency projections must agree', () => {
  const tampered = clone();
  tampered.modes[0].presets[0].revision.units[0].resolved_hz += 1;
  assert.throws(() => validateCatalogueProjection(tampered), (error) => error.code === 'server_browser_frequency_mismatch');
});

test('unreviewed or unapproved projections fail closed', () => {
  const notApproved = clone();
  notApproved.teacher_approved = false;
  assert.throws(() => validateCatalogueProjection(notApproved), (error) => error.code === 'catalogue_not_teacher_approved');
  const noCopy = clone();
  noCopy.copy.teacher_reviewed = false;
  assert.throws(() => validateCatalogueProjection(noCopy), (error) => error.code === 'copy_not_teacher_reviewed');
  const noIllustration = clone();
  noIllustration.illustration.reviewed = false;
  assert.throws(() => validateCatalogueProjection(noIllustration), (error) => error.code === 'illustration_not_reviewed');
});

test('variant keeps one stable string-to-peg mapping across all presets', () => {
  const swapped = clone();
  const units = swapped.modes[0].presets[1].revision.units;
  const firstPeg = units[0].peg_id;
  units[0].peg_id = units[1].peg_id;
  units[1].peg_id = firstPeg;
  assert.throws(() => validateCatalogueProjection(swapped), (error) => error.code === 'unstable_unit_peg_mapping');
});

test('reordered unit presentation across presets is rejected as unstable mapping', () => {
  const reordered = clone();
  const units = reordered.modes[0].presets[1].revision.units;
  reordered.modes[0].presets[1].revision.units = [units[1], units[0], units[2], units[3]];
  assert.throws(() => validateCatalogueProjection(reordered), (error) => error.code === 'unstable_unit_peg_mapping');
});

test('preset change preserves the selected unit when it exists in the next revision', () => {
  const model = createPilotModel(projection);
  model.selectUnit('setar-string-1');
  const next = model.selectPreset('fixture-shur-koron');
  assert.equal(next.selectedPresetId, 'fixture-shur-koron');
  assert.equal(next.selectedUnitId, 'setar-string-1');
  assert.equal(next.selectedUnit.pegId, 'setar-peg-1');
  assert.equal(next.selectedUnit.noteLabelFa, 'لا کرن');
  assert.ok(next.selectedUnit.targetHz < 440);
});
