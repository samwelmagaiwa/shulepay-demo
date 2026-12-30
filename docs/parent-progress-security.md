# Parent exam progress — validation & security notes

Scope: the parent's **Progress** tab (a child's marks side by side across published exams, subject by subject).
Code: `backend/app/Http/Controllers/Api/Exam/ParentResultController.php` (`progress`),
`app/Services/Exam/StudentProgressService.php`, route `GET /api/parent/exam-progress`,
`frontend/src/components/exams/ParentExamResults.vue`.

## What the parent sees

For each subject the child sat: the mark (as a % of each exam's total) and grade in every published exam, oldest first,
the change between the last two sittings (▲ up, ▼ down, ● steady = less than 2 points), "Now passing" when the previous
sitting was a fail and the latest is a pass, and the overall average per exam. A **fail** is the lowest grade band of the
scale frozen when that exam was published (primary: E, below 21; secondary: F, below 30).

## Controls

| Area | Control |
|---|---|
| Authentication / role | Sanctum session; route sits under `role:parent` (staff get 403, anonymous 401) and `plan:pro` (Basic schools past the introductory offer get 403 `PLAN_UPGRADE_REQUIRED`; a suspended school is walled off with 402). |
| Ownership (IDOR) | `student_id` is resolved only through the logged-in user's own guardian record (`guardian->students()`); another family's pupil, a missing pupil, `0` and negative ids all return the **same** 403, so existence cannot be probed. Removing the guardian link ends access immediately (nothing cached). |
| Input validation | `student_id` is `required\|integer`; text, arrays, objects, decimals and empty values are 422. |
| Tenant isolation | In production the data is the school's own database; the school comes from the tenancy context, never from a request field. A school slug that does not exist is 404. In the shared (central) database the exams are scoped by the active school; when the request names no school (the "all schools" header) the school is **pinned from the child's active enrollment**, never from the request, so the scope cannot be widened and grading is never written to no school. |
| Data minimisation | Only the child's own marks. No class positions, class averages, other pupils or names, comments or fee amounts are in the payload (tested). Marks are shown only for exams that are **published**; unpublishing removes them again. |
| Fee hold | An exam the school holds back for unpaid fees (`hold_for_fees`, outstanding balance) is left out of the table, exactly as it is hidden on the report card, so its marks cannot leak through this view. It appears once the balance is cleared. |
| Cross-school data | Exams of another school never appear, even if results exist for the same pupil id (tested centrally and in a real tenant database). |
| Class changes | Reads stored results directly (not the pupil's current class), so it keeps working after the pupil moves class; it does not rank against classmates. |
| Abuse / cost | `throttle:60,1`; at most the 12 latest published exams; a fixed number of queries (no per-subject or per-exam query loops, fee check once per academic year). Tested: the 61st request in a minute is 429. |
| Caching | Response carries `Cache-Control: no-store, private` so a child's marks are never kept by a shared device or proxy. |
| Read-only | The endpoint only reads; it creates and changes nothing. |
| Output encoding | Exam, subject and child names are rendered with Vue interpolation (escaped); no `v-html`. A reply that arrives after the modal was reopened for another child is discarded, so one child's table is never shown under another's name. |
| Errors | Refusals use the existing translated messages; no stack traces or internals in responses. |

## Tests (Feature)

`ParentProgressTest` (central database): recovery / steady / drop / overall movement, single exam, unpublished and unpublished-again
exams, fee hold, only-own-marks (no classmate, position or class average), class change, another school's exam, the "all schools"
header, absent-only subjects, malformed / missing / other-family ids, removed guardian link, no-store header, rate limit,
staff / anonymous / no-guardian refusals. `TenantParentProgressTest` (a real provisioned school database): the same recovery for the
right parent, the other parent and other child refused, unknown school 404, fee hold released when fees are paid, plan gate, suspended school.
The tests were also checked by breaking the code on purpose (removing the fee-hold rule, removing the school pinning): the matching tests fail.

## Known limits / follow-ups

- Viewing marks is not written to the audit log (the existing report-card endpoints are not either).
- The ordinary report card still computes against the pupil's **current** class, so an old report card can be incomplete after a
  promotion; the Progress table is not affected.
- Marks of different kinds of exam (quiz, mid-term, terminal) are compared as percentages; the parent sees each exam's name beside its column.
