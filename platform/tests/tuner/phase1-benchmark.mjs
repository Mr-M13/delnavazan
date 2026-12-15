#!/usr/bin/env node
/**
 * Phase 1 synthetic benchmark CLI. Reads the labelled synthetic manifest and
 * shared tuning fixtures, drives the production detector adapter/session, and
 * prints a JSON report. Exit code 1 when any pass criterion fails.
 *
 * Usage: node platform/tests/tuner/phase1-benchmark.mjs [--json] [--cases]
 */

import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { runBenchmark } from './benchmark-core.js';

const scenarioPath = fileURLToPath(new URL('../fixtures/tuner-phase1-synthetic-scenarios.json', import.meta.url));
const tuningPath = fileURLToPath(new URL('../fixtures/tuner-tuning-cases.json', import.meta.url));
const scenario = JSON.parse(readFileSync(scenarioPath, 'utf8'));
const tuning = JSON.parse(readFileSync(tuningPath, 'utf8'));
const report = runBenchmark(scenario, tuning.validRevision);
const args = new Set(process.argv.slice(2));

if (args.has('--json')) {
  process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
} else {
  console.log(`phase1 synthetic benchmark ${report.version} (synthetic-only; not real Setar evidence)`);
  for (const run of report.runs) {
    console.log(`sample rate ${run.sampleRate} Hz, window ${run.aggregate.windowMs.toFixed(2)} ms, cadence ${run.aggregate.frameCadenceMs} ms, cases ${run.aggregate.totalCases}`);
    for (const [category, summary] of Object.entries(run.aggregate.byCategory)) {
      console.log(`  ${category}: ${JSON.stringify(summary)}`);
    }
    for (const check of run.aggregate.checks) {
      console.log(`  [${check.pass ? 'PASS' : 'FAIL'}] ${check.name}: ${JSON.stringify(check.detail)}`);
    }
    if (args.has('--cases')) {
      for (const row of run.results) {
        console.log(`    ${row.id} completed=${row.completedCount} false=${row.falseCompletions} dir=${row.directionFrames} wrongDir=${row.incorrectDirectionalFrames} firstMs=${row.firstValidReadingMs} confirmMs=${row.firstCompletionMs} validRate=${row.validDetectionRate} bias=${row.acceptedBiasCents} maxAbs=${row.acceptedMaxAbsCents} reasons=${JSON.stringify(row.discardedReasons)}`);
      }
    }
  }
  console.log(`PASSED: ${report.passed}`);
}
if (!report.passed) process.exitCode = 1;
