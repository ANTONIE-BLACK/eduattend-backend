# EDU-ATTEND — Backend (XAMPP)

Plain-PHP REST backend for the EDU-ATTEND school app (attendance, students,
fees, staff, reports, ED 46 census). Each resource is a file under `api/`
called as `?action=<action>`:

`http://localhost/edu-attend/backend/api/<resource>.php?action=<action>`

## 1. Setup (XAMPP)

1. Copy the `edu-attend` folder into `htdocs`, giving
   `C:\xampp\htdocs\edu-attend\backend\...`
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Create the database: open phpMyAdmin -> **Import** -> choose
   `backend/database/edu_attend_schema.sql` -> Go.
   (Or: `mysql -u root < database/edu_attend_schema.sql`.)
4. Set the principal's password (the schema seeds an unusable placeholder).
   In the XAMPP Control Panel click **Shell**, then:
   ```
   cd C:\xampp\htdocs\edu-attend\backend
   php setup/set_principal_password.php "YourStrongPassword"
   ```
5. `config.php` already matches XAMPP defaults (`localhost` / `root` / no
   password / database `edu_attend`). Edit it only if your setup differs.
6. Test:
   ```
   curl -X POST "http://localhost/edu-attend/backend/api/auth.php?action=login" ^
     -H "Content-Type: application/json" ^
     -d "{\"username\":\"principal@school.com\",\"password\":\"YourStrongPassword\"}"
   ```
7. In the Flutter app, change the API base URL from `.../school_management/backend/api`
   to `.../edu-attend/backend/api`.

## 2. Database (edu_attend)

| Group | Tables |
|---|---|
| People & access | `staff`, `parents`, `users` (staff **or** parent login), `auth_tokens` |
| School | `classes`, `students`, `student_parents` (student <-> parent link), `attendance` |
| Fees | `payments`, `fee_structure` (not wired to the API yet) |
| Reporting | `reports`, `notifications` |
| ED 46 census | `census_forms` + `census_ict`, `census_enrolment`, `census_textbooks`, `census_staff_entries`, `census_blocks`, `census_toilets`, `census_finance`, `census_nfe`, `census_damage` |
| Views | `v_staff_with_class_count`, `v_student_payment_totals`, `v_attendance_summary` |

Already imported the first version of the schema? Run
`database/migrations/002_parents_and_notifications.sql` once instead of
re-importing (back up first), then
`php setup/backfill_parents.php --create-accounts` to turn the parent details
already stored on students into parent records and logins.

The schema does not drop an existing database. To rebuild from scratch,
uncomment the `DROP DATABASE` line at the top of the file (deletes all data).

## 3. Authentication

`auth.php?action=login` returns a bearer token; send it as
`Authorization: Bearer <token>`. Principal-only: staff registration, class
assign/unassign, census submission.

## 4. Endpoints

| File | ?action= | Method | Notes |
|---|---|---|---|
| `auth.php` | `login`, `change_password`, `logout` | POST | |
| `staff.php` | `list`, `show`, `register` | GET/POST | register: principal |
| `classes.php` | `list`, `assign`, `unassign` | GET/POST | assign/unassign: principal |
| `students.php` | `list`, `show`, `register` | GET/POST | |
| `attendance.php` | `mark`, `get` | POST/GET | one row per student per day |
| `payments.php` / `fees.php` | `record_payment`, `list` / `get_fee_structure` | POST/GET | fee structure returns an empty list |
| `reports.php` | `list`, `show`, `submit`, `update_status` | GET/POST | update_status: principal, body `{report_id, status: approved\|rejected, rejection_reason}`; pending reports only |
| `parents.php` | `children`, `payments`, `attendance` | GET | **parent role** — the Parent Screen |
| `parents.php` | `list`, `link`, `reset_password` | GET/POST | staff tools; reset_password: principal |
| `notifications.php` | `list`, `unread_count`, `mark_read`, `mark_all_read` | GET/POST | all roles incl. parent |
| `profile.php` | `update` | POST | |
| `census.php` | `submit`, `show` | POST/GET | submit: principal |

## 5. Notifications

Created automatically (a failed notification never breaks the action itself):

| Event | Who is notified | type |
|---|---|---|
| Report submitted | every principal | `report_uploaded` |
| Report approved / rejected | the staff member who uploaded it | `report_approved` / `report_rejected` |
| Fee payment recorded | the student's parents | `payment_recorded` |
| Student marked **absent** or **late** (only when the status changes) | the student's parents | `attendance_alert` |
| Student registered | the student's parents (welcome) | `student_registered` |

## 6. Parents

Registering a student with `parent_name` / `parent_phone` / `parent_email`
(optional `parent_relationship`: Mother, Father, Guardian, Other) creates or
re-uses the parent record (matched on phone or email, so siblings share one
parent), links it, and creates a login: username = email, else phone. The
response includes `parent.account.temporary_password` **once** — hand it to the
parent; they must change it at first login. Lost it? Principal calls
`parents.php?action=reset_password`.

Parent accounts are blocked from every staff endpoint (`Auth::requireAuth()`
refuses the `parent` role unless an endpoint opts in).

## 7. Known gaps

- `students.php` and `payments.php` previously had **no login check at all**; they now
  require a staff token (students: principal/bursar/teacher; payments: principal/bursar).
  Make sure the Flutter app sends the `Authorization` header on those calls.
- CORS is wide open; no login rate limiting; expired `auth_tokens` are never cleaned up.
- `display_errors` is on in several API files; turn it off before real deployment.
