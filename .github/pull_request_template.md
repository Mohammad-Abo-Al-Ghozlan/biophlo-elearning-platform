## Scope

- Handbook task IDs:
- Behavior changed / intentionally out of scope:
- Verification: commands and results; disclose blocked checks:
- Migration, deploy order, and rollback (or not applicable):

## Review checklist

- [ ] Matches an agreed decision; any unresolved owner or gate is documented.
- [ ] Both quality checks pass; changed behavior and failure paths are tested.
- [ ] No credentials, real learner records, private package uploads, or privileged frontend state.
- [ ] If DB changes: fresh migration succeeds and runtime access is only what the API needs.
- [ ] If runtime changes: course/version isolation, resume, completion vs. score, and failure cases are documented.
- [ ] A teammate has reviewed relevant API/schema contracts and frontend integration notes.
