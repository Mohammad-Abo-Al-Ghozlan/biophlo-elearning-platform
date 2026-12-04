import assert from "node:assert/strict";
import test from "node:test";
import {
  COBOTS_SCORM_STORAGE_KEY,
  DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY,
  createScorm2004Runtime,
  readScorm2004Snapshot,
} from "../../src/lib/scorm2004Runtime.ts";

function mockBrowser(t) {
  const entries = new Map();
  Object.defineProperty(globalThis, "window", {
    configurable: true,
    value: {
      localStorage: {
        getItem: (key) => entries.get(key) ?? null,
        setItem: (key, value) => entries.set(key, value),
      },
      dispatchEvent: () => true,
    },
  });
  t.after(() => { delete globalThis.window; });
}

const start = (storageKey) => createScorm2004Runtime({
  storageKey,
  learnerId: "synthetic-learner",
  learnerName: "Test Learner",
}).api;

function write(api, values) {
  for (const [field, value] of Object.entries(values)) {
    assert.equal(api.SetValue(`cmi.${field}`, value), "true");
  }
}

test("Cobots-shaped single-lesson trace resumes and preserves completion without inventing a score", (t) => {
  mockBrowser(t);
  const api = start(COBOTS_SCORM_STORAGE_KEY);
  assert.equal(api.Initialize(""), "true");
  assert.equal(api.GetValue("cmi.entry"), "ab-initio");
  write(api, { location: "lesson-1#step-2", suspend_data: "local-example", progress_measure: "0.4", exit: "suspend" });
  assert.equal(api.Commit(""), "true");
  assert.equal(api.Terminate(""), "true");
  assert.equal(readScorm2004Snapshot(COBOTS_SCORM_STORAGE_KEY).progressPercent, 40);

  const resumed = start(COBOTS_SCORM_STORAGE_KEY);
  assert.equal(resumed.Initialize(""), "true");
  assert.equal(resumed.GetValue("cmi.entry"), "resume");
  assert.equal(resumed.GetValue("cmi.location"), "lesson-1#step-2");
  assert.equal(resumed.GetValue("cmi.suspend_data"), "local-example");
  write(resumed, { completion_status: "completed", progress_measure: "1" });
  assert.equal(resumed.Terminate(""), "true");
  const finished = start(COBOTS_SCORM_STORAGE_KEY);
  assert.equal(finished.Initialize(""), "true");
  assert.equal(finished.GetValue("cmi.score.scaled"), "");
  assert.equal(readScorm2004Snapshot(COBOTS_SCORM_STORAGE_KEY).completionStatus, "completed");
  assert.equal(readScorm2004Snapshot(COBOTS_SCORM_STORAGE_KEY).successStatus, "unknown");
});

test("Digital Citizenship-shaped multi-lesson trace separates courses and retains a synthetic score", (t) => {
  mockBrowser(t);
  const api = start(DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY);
  assert.equal(api.Initialize(""), "true");
  write(api, { location: "lesson-2", suspend_data: '{"completed":[1]}', progress_measure: "0.5" });
  assert.equal(api.Terminate(""), "true");
  assert.equal(readScorm2004Snapshot(COBOTS_SCORM_STORAGE_KEY).updatedAt, null);
  assert.equal(readScorm2004Snapshot(DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY).progressPercent, 50);

  const resumed = start(DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY);
  assert.equal(resumed.Initialize(""), "true");
  assert.equal(resumed.GetValue("cmi.location"), "lesson-2");
  assert.deepEqual(JSON.parse(resumed.GetValue("cmi.suspend_data")), { completed: [1] });
  write(resumed, { completion_status: "completed", success_status: "passed", "score.scaled": "0.85" });
  assert.equal(resumed.Terminate(""), "true");

  const finished = start(DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY);
  assert.equal(finished.Initialize(""), "true");
  assert.equal(finished.GetValue("cmi.score.scaled"), "0.85");
  assert.equal(readScorm2004Snapshot(DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY).completionStatus, "completed");
  assert.equal(readScorm2004Snapshot(DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY).successStatus, "passed");
});
