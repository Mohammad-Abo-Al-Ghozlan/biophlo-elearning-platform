import { useEffect, useRef, useState } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { ApiError, apiAsset, apiData, apiRequest, field, hostedPlayerUrl, routeKey, when, type Identity } from "../../lib/api";
import type { PageDefinition } from "../../types";
import { ActionForm, ConnectedHeading, Data, NotConnected, Panel, Rows } from "./ConnectedUi";
import { Outline, type CourseOutline } from "./ConnectedPublic";

type Course = { course_id: string; title: string | null; access_active: boolean; enrolled_at: string };
type Progress = { course_id: string; title?: string | null; best_percent: number | string | null; best_score: number | string | null; seconds: number | null; completed_at: string | null; last_activity_at: string | null };
type Attempt = { id: string; course_id: string; sequence: number; completion: string | null; success: string | null; percent: string | number | null; score: string | number | null; seconds: number | null; created_at: string };
type Overview = { accessible_courses: number; completed_courses: number; continue_learning: Progress | null };
type Badge = { id: string; name: string; description: string | null; image_url: string | null; earned_at: string; revoked_at: string | null };
type Reward = { id: string; name: string; description: string | null; eligible: boolean; badge_count: number; next_threshold: number };
type Thread = { id: string; title: string; state: string; updated_at: string };
type Post = { id: string; body: string; is_mine: boolean; created_at: string; attachment_url: string | null };
type Profile = { display_name: string; avatar_media_id: string | null };
type Preferences = { locale: string; weekly_study_minutes: number; study_reminders: boolean; reduced_motion: boolean; high_contrast: boolean; captions: boolean };
type Message = { id: string; title: string; body?: string; detail?: string; read_at: string | null; created_at?: string; published_at?: string };
type Saved = { kind: "courses" | "resources" | "past-papers" | "videos"; item_id: string; saved_at: string };

function CourseCards({ courses }: { courses: Course[] }) {
  return <div className="connected-grid">{courses.map((course) => <Panel heading={course.title ?? "Archived course"} key={course.course_id}>
    <p>{course.access_active ? "Access active" : "History only"} · Enrolled {when(course.enrolled_at)}</p>
    <div className="connected-actions">
      <Link to={`/student/courses/${course.course_id}`}>Course details</Link>
      {course.access_active && <Link to={`/student/learn/${course.course_id}`}>Open course player</Link>}
    </div>
  </Panel>)}</div>;
}

function CourseDetail({ id, modulesOnly }: { id: string; modulesOnly: boolean }) {
  return <Data<Course> path={`/api/v1/me/courses/${id}`}>{(course) => <>
    <Panel heading={course.title ?? "Archived course"}>
      <p>{course.access_active ? "Access active" : "Access is no longer active. Your course history is still available."}</p>
      {course.access_active && <Link to={`/student/learn/${id}`}>Open course player</Link>}
    </Panel>
    {course.access_active && <Panel heading={modulesOnly ? "Modules and lessons" : "Course outline"}>
      <Data<{ modules: CourseOutline }> path={`/api/v1/me/courses/${id}/modules`}>{({ modules }) => <Outline modules={modules} />}</Data>
    </Panel>}
  </>}</Data>;
}

function CoursePlayer({ id }: { id: string }) {
  const [link, setLink] = useState<string>();
  const [expanded, setExpanded] = useState(false);
  const stage = useRef<HTMLElement>(null);
  useEffect(() => {
    if (!expanded) return;
    const previous = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    const close = (e: KeyboardEvent) => { if (e.key === "Escape") setExpanded(false); };
    window.addEventListener("keydown", close);
    return () => {
      window.removeEventListener("keydown", close);
      document.body.style.overflow = previous;
    };
  }, [expanded]);
  async function fullscreen() {
    if (expanded) { setExpanded(false); return; }
    try {
      if (document.fullscreenElement === stage.current) await document.exitFullscreen();
      else if (stage.current?.requestFullscreen) await stage.current.requestFullscreen();
      else setExpanded(true);
    } catch {
      setExpanded(true);
    }
  }
  return <Panel heading="Course player">
    {!link ? <ActionForm idempotent label="Start or resume course" onSubmit={async (values) => {
      const launch = await apiData<{ url: string; origin: string }>("/api/v1/learning/launches", {
        method: "POST", body: { course_id: id, request_id: field(values, "_operation"), restart: values.has("restart") },
      });
      const safe = hostedPlayerUrl(launch.url, launch.origin);
      if (!safe) throw new ApiError(0, "The course launched from an unsupported origin.");
      setLink(safe);
    }}><label className="connected-check"><input type="checkbox" name="restart" /> Start a new attempt after the previous attempt is complete</label></ActionForm> :
      <section className={`connected-player${expanded ? " connected-player--expanded" : ""}`} ref={stage} aria-label="Hosted course player">
        <div className="connected-actions">
          <button type="button" onClick={() => void fullscreen()}>{expanded ? "Exit expanded view" : "Toggle fullscreen"}</button>
          <button type="button" onClick={() => { if (document.fullscreenElement === stage.current) void document.exitFullscreen().catch(() => {}); setExpanded(false); setLink(undefined); }}>Return to course</button>
        </div>
        <iframe title="BIOPHLO course content" src={link} sandbox="allow-scripts allow-same-origin allow-forms" allow="fullscreen" allowFullScreen referrerPolicy="no-referrer" />
      </section>}
    <p>Course progress is recorded by the learning provider. Returning to this page does not mark the lesson complete.</p>
  </Panel>;
}

function BadgeCard({ badge }: { badge: Badge }) {
  const artwork = apiAsset(badge.image_url);
  return <Panel heading={badge.name}>
    {artwork && <img className="connected-badge" src={artwork} alt={`${badge.name} badge`} />}
    <p>{badge.description}</p><small>{badge.revoked_at ? `Revoked ${when(badge.revoked_at)}` : `Earned ${when(badge.earned_at)}`}</small>
  </Panel>;
}

function Wallet() {
  return <>
    <Rows<Badge> path="/api/v1/me/badges" empty="No badges earned yet.">
      {(badges) => <div className="connected-grid">{badges.map((badge) => <BadgeCard key={badge.id} badge={badge} />)}</div>}
    </Rows>
    <Panel heading="Rewards">
      <Rows<Reward> path="/api/v1/me/rewards">{(rules, refresh) => <div className="connected-grid">{rules.map((rule) => <Panel key={rule.id} heading={rule.name}>
        <p>{rule.description}</p><p>{rule.badge_count} badges earned · threshold {rule.next_threshold}</p>
        {rule.eligible && <ActionForm idempotent label="Redeem reward" onSubmit={async (values) => {
          await apiRequest(`/api/v1/me/rewards/${rule.id}/redeem`, { method: "POST", body: { request_id: field(values, "_operation") } }); refresh();
        }} />}
      </Panel>)}</div>}</Rows>
    </Panel>
    <Panel heading="Redemption history">
      <Rows<{ id: string; kind: string; target_id: string; redeemed_at: string }> path="/api/v1/me/reward-redemptions">
        {(records) => <ul>{records.map((item) => <li key={item.id}>{when(item.redeemed_at)} · {item.kind === "bonus_resource" ?
          <a href={`/api/v1/me/reward-redemptions/${item.id}/download`}>Download earned resource</a> :
          <Link to={`/student/courses/${item.target_id}`}>Open unlocked course</Link>}</li>)}</ul>}
      </Rows>
    </Panel>
  </>;
}

function Inbox({ kind }: { kind: "notifications" | "announcements" }) {
  const path = `/api/v1/me/${kind}`;
  return <Rows<Message> path={path}>{(entries, refresh) => <>
    <ActionForm label="Mark all as read" onSubmit={async () => { await apiRequest(`${path}/read-all`, { method: "POST" }); refresh(); }} />
    <div className="connected-stack">{entries.map((entry) => <Panel key={entry.id} heading={entry.title}>
      <p className="connected-text">{entry.body ?? entry.detail}</p>
      <small>{when(entry.published_at ?? entry.created_at)} · {entry.read_at ? "Read" : "Unread"}</small>
      <ActionForm label={entry.read_at ? "Mark unread" : "Mark read"} onSubmit={async () => {
        await apiRequest(`${path}/${entry.id}`, { method: "PATCH", body: { read: !entry.read_at } }); refresh();
      }} />
    </Panel>)}</div>
  </>}</Rows>;
}

function LearnerSettings({ kind, identity }: { kind: "profile" | "preferences"; identity: Identity }) {
  if (kind === "profile") return <Data<Profile> path="/api/v1/me/profile">{(profile) => <Panel heading="Profile">
    <p>Signed in as {identity.email}</p><ActionForm label="Save display name" success="Profile saved." onSubmit={(values) =>
      apiRequest("/api/v1/me/profile", { method: "PATCH", body: { display_name: field(values, "display_name") || null } })}>
      <label>Display name<input name="display_name" defaultValue={profile.display_name} minLength={2} maxLength={120} /></label>
    </ActionForm>
  </Panel>}</Data>;
  return <Data<Preferences> path="/api/v1/me/preferences">{(preferences) => <Panel heading="Learning preferences">
    <ActionForm label="Save preferences" success="Preferences saved." onSubmit={(values) => apiRequest("/api/v1/me/preferences", {
      method: "PATCH", body: {
        locale: field(values, "locale"), weekly_study_minutes: Number(field(values, "weekly_study_minutes")),
        ...Object.fromEntries(["study_reminders", "reduced_motion", "high_contrast", "captions"].map((key) => [key, values.has(key)])),
      },
    })}>
      <label>Language<select name="locale" defaultValue={preferences.locale}><option value="en">English</option><option value="ar">Arabic</option></select></label>
      <label>Study minutes per week<input type="number" name="weekly_study_minutes" min={5} max={840} defaultValue={preferences.weekly_study_minutes} required /></label>
      {(["study_reminders", "reduced_motion", "high_contrast", "captions"] as const).map((key) =>
        <label className="connected-check" key={key}><input type="checkbox" name={key} defaultChecked={preferences[key]} /> {key.replaceAll("_", " ")}</label>)}
    </ActionForm>
  </Panel>}</Data>;
}

function TicketAttachment() {
  return <label>Scanned PDF media ID (optional)<input name="attachment_id" maxLength={36} placeholder="Use an approved support PDF media ID" /></label>;
}

export function ThreadPosts({ path, channel, open = true, ticket = false }: { path: string; channel: string; open?: boolean; ticket?: boolean }) {
  const [revision, setRevision] = useState(0);
  return <>
    {open && <ActionForm idempotent label={channel === "answers" ? "Post answer" : "Send reply"} success="Reply sent." onSubmit={async (values) => {
      const attachment = field(values, "attachment_id").trim();
      await apiRequest(path, { method: "POST", body: {
        body: field(values, "body"), request_id: field(values, "_operation"), ...(ticket && attachment ? { attachment_id: attachment } : {}),
      } });
      setRevision((v) => v + 1);
    }}>
      <label>Reply<textarea name="body" required maxLength={6000} /></label>{ticket && <TicketAttachment />}
    </ActionForm>}
    <Rows<Post> key={revision} path={path}>{(posts) => <ol className="connected-stack">{posts.map((post) => <li key={post.id}>
      <small>{post.is_mine ? "You" : "Participant"} · {when(post.created_at)}</small>
      <p className="connected-text">{post.body}</p>{apiAsset(post.attachment_url) && <a href={apiAsset(post.attachment_url)}>Download attachment</a>}
    </li>)}</ol>}</Rows>
  </>;
}

function Tickets({ id }: { id?: string }) {
  const navigate = useNavigate();
  if (id) return <Panel heading="Support conversation"><ThreadPosts path={`/api/v1/me/tickets/${id}/messages`} channel="messages" ticket /></Panel>;
  return <>
    <Panel heading="New support ticket"><ActionForm idempotent label="Open support ticket" onSubmit={async (values) => {
      const attachment = field(values, "attachment_id").trim();
      const ticket = await apiData<Thread>("/api/v1/me/tickets", { method: "POST", body: {
        title: field(values, "title"), body: field(values, "body"), request_id: field(values, "_operation"), ...(attachment ? { attachment_id: attachment } : {}),
      } });
      navigate(`/student/support/${ticket.id}`);
    }}>
      <label>Subject<input name="title" maxLength={180} required /></label><label>Question<textarea name="body" maxLength={6000} required /></label><TicketAttachment />
    </ActionForm></Panel>
    <Rows<Thread> path="/api/v1/me/tickets">{(tickets) => <ul>{tickets.map((ticket) => <li key={ticket.id}><Link to={`/student/support/${ticket.id}`}>{ticket.title}</Link> · {ticket.state}</li>)}</ul>}</Rows>
  </>;
}

function Discussions({ kind }: { kind: "questions" | "conversations" }) {
  const [query, setQuery] = useSearchParams();
  const selectedCourse = routeKey(query.get("course") ?? undefined);
  const selectedThread = routeKey(query.get("thread") ?? undefined);
  const isQa = kind === "questions";
  return <>
    <Rows<Course> path="/api/v1/me/courses">{(courses) => <div className="connected-actions">{courses.filter((c) => c.access_active).map((course) =>
      <button type="button" key={course.course_id} onClick={() => setQuery({ course: course.course_id })}>{course.title ?? course.course_id}</button>)}</div>}</Rows>
    {selectedCourse && <Panel heading={isQa ? "Ask about this course" : "Contact the assigned instructor"}>
      <ActionForm idempotent={isQa} label={isQa ? "Post question" : "Open conversation"} onSubmit={async (values) => {
        const entry = await apiData<Thread>(`/api/v1/${kind}`, {
          method: "POST", body: { course_id: selectedCourse, ...(isQa ? {
            title: field(values, "title"), body: field(values, "body"), request_id: field(values, "_operation"),
          } : {}) },
        });
        setQuery({ course: selectedCourse, thread: entry.id });
      }}>
        {isQa && <><label>Title<input name="title" maxLength={180} required /></label><label>Question<textarea name="body" maxLength={6000} required /></label></>}
      </ActionForm>
    </Panel>}
    {(!isQa || selectedCourse) && <Rows<Thread> key={selectedThread ?? selectedCourse ?? kind} path={`/api/v1/${kind}${isQa ? `?course_id=${selectedCourse}` : ""}`}>
      {(threads) => <ul>{threads.map((thread) => <li key={thread.id}><button type="button" onClick={() => setQuery({ ...(selectedCourse ? { course: selectedCourse } : {}), thread: thread.id })}>{thread.title} · {thread.state}</button></li>)}</ul>}
    </Rows>}
    {selectedThread && <Panel heading={isQa ? "Answers" : "Messages"}><ThreadPosts key={selectedThread} path={`/api/v1/${kind}/${selectedThread}/${isQa ? "answers" : "messages"}`} channel={isQa ? "answers" : "messages"} /></Panel>}
  </>;
}

export function ConnectedStudent({ page, keyPart, identity }: { page: PageDefinition; keyPart?: string; identity: Identity }) {
  let body;
  switch (page.id) {
    case "student-home":
      body = <Data<Overview> path="/api/v1/me/dashboard">{(overview) => <>
        <div className="connected-grid"><Panel heading="Accessible courses"><strong>{overview.accessible_courses}</strong></Panel>
          <Panel heading="Completed courses"><strong>{overview.completed_courses}</strong></Panel></div>
        {overview.continue_learning ? <Panel heading="Continue learning"><Link to={`/student/learn/${overview.continue_learning.course_id}`}>{overview.continue_learning.title ?? "Resume your course"}</Link></Panel> : <p>Start an accessible course to build your progress.</p>}
        <Link to="/student/courses">View my courses</Link>
      </>}</Data>;
      break;
    case "student-courses": body = <Rows<Course> path="/api/v1/me/courses" empty="You are not enrolled in any courses yet.">{(rows) => <CourseCards courses={rows} />}</Rows>; break;
    case "student-course-details":
    case "course-modules": body = keyPart && <CourseDetail id={keyPart} modulesOnly={page.id === "course-modules"} />; break;
    case "course-player":
    case "rise-cobots-player":
    case "rise-digital-citizenship-player": body = keyPart && <CoursePlayer id={keyPart} />; break;
    case "progress-results": body = <Rows<Progress> path="/api/v1/me/progress" empty="No verified course progress yet.">{(rows) => <div className="connected-grid">
      {rows.map((item) => <Panel heading={item.title ?? "Course"} key={item.course_id}><p>Completion: {item.best_percent === null ? "not reported" : `${item.best_percent}%`}</p>
        <p>Best score: {item.best_score === null ? "not reported" : item.best_score}</p><small>Last activity: {when(item.last_activity_at)}</small></Panel>)}
    </div>}</Rows>; break;
    case "attempts-scores": body = <Rows<Attempt> path="/api/v1/me/attempts">{(rows) => <ul>{rows.map((attempt) => <li key={attempt.id}><Link to={`/student/courses/${attempt.course_id}`}>Course</Link> · attempt {attempt.sequence} · {attempt.completion ?? "not reported"} · score {attempt.score ?? "not reported"}</li>)}</ul>}</Rows>; break;
    case "achievements":
    case "badge-wallet": body = <Wallet />; break;
    case "badge-details": body = keyPart && <Data<Badge> path={`/api/v1/me/badges/${keyPart}`}>{(badge) => <BadgeCard badge={badge} />}</Data>; break;
    case "notifications":
    case "announcements": body = <Inbox kind={page.id} />; break;
    case "student-profile": body = <LearnerSettings kind="profile" identity={identity} />; break;
    case "learning-preferences": body = <LearnerSettings kind="preferences" identity={identity} />; break;
    case "support-requests":
    case "support-request-details": body = <Tickets id={keyPart} />; break;
    case "course-qa": body = <Discussions kind="questions" />; break;
    case "messages": body = <Discussions kind="conversations" />; break;
    case "saved-resources": body = <Rows<Saved> path="/api/v1/me/saved">{(saved, refresh) => <div className="connected-stack">{saved.map((item) =>
      <Panel key={`${item.kind}:${item.item_id}`} heading={item.kind}><small>Saved {when(item.saved_at)} · {item.item_id}</small>
        <Link to={`/${item.kind}`}>Browse {item.kind}</Link>
        <ActionForm label="Remove saved item" onSubmit={async () => {
          await apiRequest(`/api/v1/me/saved/${item.kind}/${item.item_id}`, { method: "DELETE" }); refresh();
        }} />
      </Panel>)}</div>}</Rows>; break;
    case "security-devices": body = <Panel heading="Account security"><Link to="/auth/forgot-password">Password reset</Link><p>Only one active browser session is permitted. Signing in elsewhere revokes the previous session.</p></Panel>; break;
    default: body = <NotConnected />;
  }
  return <><ConnectedHeading title={page.title} />{body || <NotConnected />}</>;
}
