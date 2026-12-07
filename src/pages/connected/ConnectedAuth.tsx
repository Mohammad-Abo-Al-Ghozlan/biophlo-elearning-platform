import { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { ApiError, apiData, apiRequest, currentIdentity, field, isStaff } from "../../lib/api";
import type { PageDefinition } from "../../types";
import { ActionForm, ConnectedHeading, Panel } from "./ConnectedUi";

type Setup = { secret: string; uri: string };
type Recovery = { recovery_codes: string[] };

export function ConnectedAuth({ page }: { page: PageDefinition }) {
  const navigate = useNavigate();
  const [setup, setSetup] = useState<Setup>();
  const [recovery, setRecovery] = useState<string[]>();
  const [step, setStep] = useState<"challenge" | "setup">(
    new URLSearchParams(window.location.search).get("setup") === "1" ? "setup" : "challenge",
  );
  const [reset] = useState(() => new URLSearchParams(window.location.hash.slice(1)));
  useEffect(() => {
    if (page.id === "reset-password" && window.location.hash) {
      window.history.replaceState(window.history.state, "", window.location.pathname + window.location.search);
    }
  }, [page.id]);

  async function finishSignIn() {
    try {
      const identity = await currentIdentity();
      navigate(isStaff(identity) ? "/admin" : "/student", { replace: true });
    } catch (error) {
      if (error instanceof ApiError && error.status === 403) {
        navigate("/auth/verify-email", { replace: true });
      } else {
        throw error;
      }
    }
  }

  let content;
  switch (page.id) {
    case "sign-up":
      content = <ActionForm label="Create learner account" onSubmit={async (values) => {
        await apiRequest("/register", { method: "POST", body: {
          name: field(values, "name"), email: field(values, "email"), password: field(values, "password"),
          password_confirmation: field(values, "password_confirmation"),
        } });
        navigate("/auth/verify-email", { replace: true });
      }}>
        <label>Name<input name="name" autoComplete="name" maxLength={120} required /></label>
        <label>Email<input name="email" type="email" autoComplete="email" required /></label>
        <Password newPassword confirm />
      </ActionForm>;
      break;
    case "login":
      content = <ActionForm label="Log in" onSubmit={async (values) => {
        const reply = await apiRequest<{ two_factor?: boolean; enrollment_required?: boolean }>("/login", {
          method: "POST", body: { email: field(values, "email"), password: field(values, "password") },
        });
        if (reply?.two_factor) navigate(`/auth/two-factor${reply.enrollment_required ? "?setup=1" : ""}`, { replace: true });
        else await finishSignIn();
      }}>
        <label>Email<input name="email" type="email" autoComplete="username" required /></label>
        <Password />
        <Link to="/auth/forgot-password">Forgot password?</Link>
      </ActionForm>;
      break;
    case "verify-email":
      content = <><p>Open the verification link in the browser where you signed up or signed in.</p>
        <ActionForm label="I’ve verified my email" onSubmit={async () => {
          const identity = await currentIdentity();
          navigate(isStaff(identity) ? "/admin" : "/student", { replace: true });
        }} />
        <ActionForm label="Send another verification email" success="Verification requested." onSubmit={() => apiRequest("/email/verification-notification", { method: "POST" })} /></>;
      break;
    case "forgot-password":
      content = <ActionForm label="Request reset link" success="If the account is eligible, a reset email will be sent." onSubmit={(values) =>
        apiRequest("/forgot-password", { method: "POST", body: { email: field(values, "email") } })}>
        <label>Email<input name="email" type="email" autoComplete="email" required /></label>
      </ActionForm>;
      break;
    case "reset-password":
      content = reset.has("token") && reset.has("email") ? <ActionForm label="Set new password" onSubmit={async (values) => {
        await apiRequest("/reset-password", { method: "POST", body: {
          email: reset.get("email"), token: reset.get("token"), password: field(values, "password"),
          password_confirmation: field(values, "password_confirmation"),
        } });
        navigate("/auth/login", { replace: true });
      }}><Password newPassword confirm /></ActionForm> : <p>The reset link is missing or expired. <Link to="/auth/forgot-password">Request another link.</Link></p>;
      break;
    default:
      content = recovery ? <>
        <p>Save these one-time recovery codes somewhere private. They won’t be shown again.</p>
        <ul>{recovery.map((code) => <li key={code}><code>{code}</code></li>)}</ul>
        <button type="button" onClick={() => { setRecovery(undefined); void finishSignIn().catch(() => navigate("/auth/login")); }}>I saved my recovery codes</button>
      </> : step === "setup" ? <>
        {!setup && <ActionForm label="Get authenticator setup key" onSubmit={async () => setSetup(await apiData<Setup>("/mfa/setup", { method: "POST" }))} />}
        {setup && <><p>Add this key to your authenticator application, then enter the displayed code.</p><code>{setup.secret}</code>
          <ActionForm label="Confirm authenticator" onSubmit={async (values) => {
            const result = await apiData<Recovery>("/mfa/confirm", { method: "POST", body: { code: field(values, "code") } });
            setSetup(undefined);
            setRecovery(result.recovery_codes);
          }}><label>Authenticator code<input name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" required /></label></ActionForm></>}
      </> : <>
        <ActionForm label="Verify and sign in" onSubmit={async (values) => {
          await apiRequest("/mfa/challenge", { method: "POST", body: { code: field(values, "code").trim() } });
          await finishSignIn();
        }}><label>Authenticator or recovery code<input name="code" autoComplete="one-time-code" maxLength={20} required /></label></ActionForm>
        <button type="button" onClick={() => setStep("setup")}>Set up an authenticator</button>
      </>;
  }

  return <div className="connected-app connected-auth">
    <ConnectedHeading title={page.title} detail={page.description} />
    <Panel heading="BIOPHLO account">
      {content}
      <div className="connected-actions">{page.id !== "login" && <Link to="/auth/login">Log in</Link>}{page.id !== "sign-up" && <Link to="/auth/sign-up">Create an account</Link>}</div>
    </Panel>
  </div>;
}

function Password({ newPassword = false, confirm = false }: { newPassword?: boolean; confirm?: boolean }) {
  return <>
    <label>{newPassword ? "New password" : "Password"}<input name="password" type="password" autoComplete={newPassword ? "new-password" : "current-password"} minLength={newPassword ? 12 : undefined} maxLength={128} required /></label>
    {confirm && <label>Confirm password<input name="password_confirmation" type="password" autoComplete="new-password" minLength={12} maxLength={128} required /></label>}
  </>;
}
