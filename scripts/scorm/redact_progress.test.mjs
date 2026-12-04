import assert from "node:assert/strict";
import test from "node:test";
import { redactProgress } from "./redact_progress.mjs";

test("vendor evidence outputs four allowlisted metrics, not identities or raw values", () => {
  assert.deepEqual(redactProgress({
    id: "registration-private",
    learner: { email: "synthetic@example.test" },
    course: { id: "course-private" },
    registrationCompletion: "COMPLETED",
    registrationSuccess: "PASSED",
    registrationCompletionAmount: 1,
    score: { scaled: 93 },
  }), { completion: "COMPLETED", success: "PASSED", progressFraction: 1, scorePercent: 93 });
});

test("completion, success and score are independent; missing is not zero", () => {
  assert.deepEqual(redactProgress({
    registrationCompletion: "COMPLETED",
    registrationSuccess: "UNKNOWN",
    score: { scaled: null },
  }), { completion: "COMPLETED", success: "UNKNOWN", progressFraction: null, scorePercent: null });
  assert.deepEqual(redactProgress({
    registrationCompletion: "INCOMPLETE",
    registrationSuccess: "FAILED",
    registrationCompletionAmount: 0,
    score: { scaled: 0 },
  }), { completion: "INCOMPLETE", success: "FAILED", progressFraction: 0, scorePercent: 0 });
  assert.throws(() => redactProgress({ error: "not a result" }), TypeError);
});
