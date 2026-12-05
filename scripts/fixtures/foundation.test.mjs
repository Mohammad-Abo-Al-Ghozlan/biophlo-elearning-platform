import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { makeCategory, makeUser } from "./factories.mjs";
import { buildFoundationFixtures } from "./foundation.mjs";

test("the seed command emits identical, parseable fixture JSON on repeated runs", () => {
  const command = fileURLToPath(new URL("../seed-fixtures.mjs", import.meta.url));
  const run = () => execFileSync(process.execPath, [command], { encoding: "utf8" });

  const first = run();
  assert.equal(run(), first);
  assert.deepEqual(JSON.parse(first), buildFoundationFixtures());
  const stored = readFileSync(new URL("../../backend/database/fixtures/foundation.json", import.meta.url), "utf8");
  assert.deepEqual(JSON.parse(stored), JSON.parse(first));
});

test("factory IDs are stable across field changes and unique across kinds and keys", () => {
  const learner = makeUser("example", { displayName: "Example Learner" });
  const renamed = makeUser("example", { displayName: "Renamed Learner" });
  const otherLearner = makeUser("other", { displayName: "Example Learner" });
  const category = makeCategory("example", { name: "Example Category", sortOrder: 1 });

  assert.equal(learner.id, renamed.id);
  assert.notEqual(learner.id, otherLearner.id);
  assert.notEqual(learner.id, category.id);
});

test("fixtures contain unique IDs and valid domain relationships", () => {
  const { users, categories, courses, course_modules: modules, course_lessons: lessons,
    resources, cohorts, cohort_members: memberships } =
    buildFoundationFixtures();
  const groups = [users, categories, courses, modules, lessons, resources, cohorts, memberships];
  assert.ok(groups.every((group) => group.length > 0));

  const records = groups.flat();
  const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
  assert.ok(records.every(({ id }) => uuid.test(id)));
  assert.equal(new Set(records.map(({ id }) => id)).size, records.length);
  for (const group of [categories, courses, resources]) {
    assert.equal(new Set(group.map(({ slug }) => slug)).size, group.length);
  }

  const userById = new Map(users.map((user) => [user.id, user]));
  const categoryIds = new Set(categories.map(({ id }) => id));
  const courseById = new Map(courses.map((course) => [course.id, course]));
  const moduleById = new Map(modules.map((module) => [module.id, module]));
  const cohortIds = new Set(cohorts.map(({ id }) => id));

  for (const course of courses) {
    assert.ok(categoryIds.has(course.category_id));
    assert.equal(userById.get(course.instructor_id)?.role, "instructor");
  }
  for (const module of modules) {
    assert.ok(courseById.has(module.course_id));
    assert.ok(lessons.some((lesson) => lesson.module_id === module.id));
  }
  for (const lesson of lessons) assert.ok(moduleById.has(lesson.module_id));
  for (const resource of resources) {
    assert.ok(categoryIds.has(resource.category_id));
    assert.equal(courseById.get(resource.course_id)?.category_id, resource.category_id);
  }
  for (const member of memberships) {
    assert.ok(cohortIds.has(member.cohort_id));
    assert.equal(userById.get(member.learner_id)?.role, "learner");
  }
  const memberPairs = memberships.map(({ cohort_id, learner_id }) => `${cohort_id}:${learner_id}`);
  assert.equal(new Set(memberPairs).size, memberships.length);
});

test("accounts use unique synthetic email addresses and carry no credentials", () => {
  const { users } = buildFoundationFixtures();
  assert.equal(new Set(users.map(({ email }) => email)).size, users.length);

  const fixtureUserFields = [
    "id", "display_name", "email", "role", "status", "email_verified_at", "created_at",
  ];
  for (const user of users) {
    assert.match(user.email, /^[a-z0-9-]+@biophlo\.example\.test$/);
    assert.deepEqual(Object.keys(user).sort(), [...fixtureUserFields].sort());
  }
  assert.ok(users.some(({ status }) => status === "suspended"));
  assert.ok(users.some(({ email_verified_at }) => email_verified_at === null));
});
