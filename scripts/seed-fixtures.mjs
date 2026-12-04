import { buildFoundationFixtures } from "./fixtures/foundation.mjs";

process.stdout.write(`${JSON.stringify(buildFoundationFixtures(), null, 2)}\n`);
