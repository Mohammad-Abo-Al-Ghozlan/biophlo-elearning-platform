import { readFile } from "node:fs/promises";
import { pathToFileURL } from "node:url";

const completionStatuses = new Set(["UNKNOWN", "COMPLETED", "INCOMPLETE", "NOT_ATTEMPTED"]);
const successStatuses = new Set(["UNKNOWN", "PASSED", "FAILED"]);
const numberInRange = (value, max) => typeof value === "number" && Number.isFinite(value)
  && value >= 0 && value <= max ? value : null;

// Evidence only; this intentionally does not accept credentials or call any provider.
export function redactProgress(record) {
  if (!record || typeof record !== "object" || Array.isArray(record)
    || !("registrationCompletion" in record || "registrationSuccess" in record)) {
    throw new TypeError("Expected a SCORM Cloud v2 registration progress object.");
  }

  return {
    completion: completionStatuses.has(record.registrationCompletion) ? record.registrationCompletion : null,
    success: successStatuses.has(record.registrationSuccess) ? record.registrationSuccess : null,
    progressFraction: numberInRange(record.registrationCompletionAmount, 1),
    // Cloud reports 0..100. This is not the raw SCORM cmi.score.scaled value.
    scorePercent: numberInRange(record.score?.scaled, 100),
  };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    if (process.argv.length !== 3) throw new Error("One local JSON file is required.");
    const record = JSON.parse(await readFile(process.argv[2], "utf8"));
    console.log(JSON.stringify(redactProgress(record), null, 2));
  } catch {
    console.error("Usage: node scripts/scorm/redact_progress.mjs <SCORM Cloud progress JSON file>");
    process.exitCode = 1;
  }
}
