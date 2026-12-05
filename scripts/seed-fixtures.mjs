import { writeFileSync } from "node:fs";
import { buildFoundationFixtures } from "./fixtures/foundation.mjs";

const fixtures = `${JSON.stringify(buildFoundationFixtures(), null, 2)}\n`;

if (process.argv.length === 2) {
  process.stdout.write(fixtures);
} else if (process.argv.length === 3 && process.argv[2] === "--write") {
  writeFileSync(new URL("../backend/database/fixtures/foundation.json", import.meta.url), fixtures);
} else {
  process.stderr.write("Usage: node scripts/seed-fixtures.mjs [--write]\n");
  process.exitCode = 1;
}
