import {
  makeCategory,
  makeCohort,
  makeCohortMember,
  makeCourse,
  makeResource,
  makeUser,
} from "./factories.mjs";

export function buildFoundationFixtures() {
  const instructor = makeUser("instructor", {
    displayName: "Fixture Instructor",
    role: "instructor",
  });
  const learnerA = makeUser("learner-a", { displayName: "Fixture Learner A" });
  const learnerB = makeUser("learner-b", { displayName: "Fixture Learner B" });
  const unverifiedLearner = makeUser("learner-unverified", {
    displayName: "Fixture Unverified Learner",
    verified: false,
  });
  const suspendedLearner = makeUser("learner-suspended", {
    displayName: "Fixture Suspended Learner",
    status: "suspended",
  });

  const cellBiology = makeCategory("cell-biology", { name: "Fixture Cell Biology", sortOrder: 1 });
  const ecology = makeCategory("ecology", { name: "Fixture Ecology", sortOrder: 2 });

  const cells = makeCourse("cells", {
    title: "Fixture Course on Cells",
    summary: "Compare cell diagrams and identify the structures shown.",
    category: cellBiology,
    instructor,
    status: "published",
    visibility: "public",
  });
  const ecosystems = makeCourse("ecosystems", {
    title: "Fixture Course on Ecosystems",
    summary: "Use an example food web to describe how organisms interact.",
    category: ecology,
    instructor,
  });

  const cellGuide = makeResource("cell-diagram-guide", {
    title: "Fixture Cell Diagram Guide",
    summary: "A reference for labeling structures in a practice diagram.",
    category: cellBiology,
    course: cells,
    status: "published",
    visibility: "public",
  });
  const ecologyWorksheet = makeResource("food-web-worksheet", {
    title: "Fixture Food Web Worksheet",
    summary: "Practice identifying producers and consumers in a food web.",
    category: ecology,
    course: ecosystems,
  });

  const cohortA = makeCohort("a", {
    name: "Fixture Cohort A",
    description: "Two learners for roster and scoped-list tests.",
  });
  const cohortB = makeCohort("b", {
    name: "Fixture Cohort B",
    description: "One shared member for testing cohort isolation.",
  });

  return {
    fixture_version: 1,
    users: [instructor, learnerA, learnerB, unverifiedLearner, suspendedLearner],
    categories: [cellBiology, ecology],
    courses: [cells, ecosystems],
    resources: [cellGuide, ecologyWorksheet],
    cohorts: [cohortA, cohortB],
    cohort_members: [
      makeCohortMember(cohortA, learnerA),
      makeCohortMember(cohortA, learnerB),
      makeCohortMember(cohortB, learnerB),
    ],
  };
}
