# Q06 notification inbox and templates

| Methods | Path under `/api/v1` | Behavior |
| --- | --- | --- |
| GET | `/me/notifications` | Returns the authenticated user's inbox, newest first |
| PATCH | `/me/notifications/{id}` | Sets read state from `{"read": true}` or `{"read": false}` |
| POST | `/me/notifications/read-all` | Marks the authenticated user's visible inbox read and returns 204 |
| DELETE | `/me/notifications/{id}` | Dismisses a notification and returns 204 |
| GET, PATCH | `/me/notification-preferences` | Reads or updates the user's notification switches |
| GET, POST | `/admin/notification-templates` | Lists or creates in-app templates |
| GET, PATCH | `/admin/notification-templates/{id}` | Reads or updates one template |

The inbox resolves the recipient from the authenticated identity's UUID. Another user's notification ID returns 404. Lists accept `kind` (`course`, `answer`, `achievement`, `digest`, or `security`), `unread=true` for unread items or `unread=false` for read items, and the usual `page` and `per_page` parameters. The response includes `meta.unread_count` for the whole visible inbox, regardless of filters.

The writable preferences are `course_updates`, `answers_and_messages`, and `weekly_digest`. Course updates and answers/messages default to on. The digest defaults to off. Preferences affect future publication. PATCH preserves omitted switches and rejects unknown fields. Security notices ignore these switches, remain available after reading, and return 409 on dismissal.

## Templates

The `manage-notification-templates` ability protects admin routes. Create with `event_key`, `channel: "in_app"`, `locale`, `title_template`, and `body_template`. Explicitly set `enabled: true` to use the template. Each event, channel, and locale has one template. A PATCH takes the current `version` and changes to text or `enabled`. A stale version returns 409. Disable a template to stop publication in that locale.

Template text uses `{{ placeholder }}` tokens from the server's event-specific allowlist. Unknown or malformed tokens and markup return 422. The response includes the permitted `placeholders`. Payload values render once as plain text. Optional action links use simple site-relative paths.

| Event key | Payload fields | Preference |
| --- | --- | --- |
| `announcement` | `announcement_title` | `course_updates` |
| `course_update` | `course_title` | `course_updates` |
| `answer` | `question_title`, `author_name` | `answers_and_messages` |
| `message` | `sender_name` | `answers_and_messages` |
| `achievement` | `badge_name` | Always eligible |
| `weekly_digest` | `week_label` | `weekly_digest` |

## Integration

After the source event commits, call `NotificationPublisher::publish()` with a recipient UUID already cleared by the source feature's audience rules. Payloads must supply exactly the fields in the table as strings. An enabled template for the requested locale takes priority, with English fallback when the requested locale has no template. A disabled template suppresses publication for its locale. Persisted rows contain the rendered text.

Q01 connects announcement events after audience checks. I07 can expose the same notification preferences in its combined preferences endpoint. I09 connects account security events through `publishSecurityNotice()`, which uses fixed copy and bypasses optional templates and preferences. The application still needs I01/I05 to supply real authenticated identities and administrator grants. Q07 owns transactional email.
