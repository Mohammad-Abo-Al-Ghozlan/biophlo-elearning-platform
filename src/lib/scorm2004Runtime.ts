export type Scorm2004Values = Record<string, string>;

export const COBOTS_SCORM_STORAGE_KEY = "biophlo-scorm-cobots-v1";
export const DIGITAL_CITIZENSHIP_SCORM_STORAGE_KEY = "biophlo-scorm-digital-citizenship-v1";

export type Scorm2004Snapshot = {
  completionStatus: string;
  successStatus: string;
  progressPercent: number;
  location: string;
  updatedAt: string | null;
};

export type Scorm2004Api = {
  Initialize: (parameter: string) => "true" | "false";
  Terminate: (parameter: string) => "true" | "false";
  GetValue: (element: string) => string;
  SetValue: (element: string, value: string) => "true" | "false";
  Commit: (parameter: string) => "true" | "false";
  GetLastError: () => string;
  GetErrorString: (errorCode: string) => string;
  GetDiagnostic: (errorCode: string) => string;
};

declare global {
  interface Window {
    API_1484_11?: Scorm2004Api;
  }
}

type StoredScormState = {
  values: Scorm2004Values;
  updatedAt: string;
};

type RuntimeOptions = {
  storageKey: string;
  learnerId: string;
  learnerName: string;
  onCommit?: (snapshot: Scorm2004Snapshot) => void;
};

const ERROR_MESSAGES: Record<string, string> = {
  "0": "No error",
  "101": "General exception",
  "102": "General initialization failure",
  "103": "Already initialized",
  "112": "Termination before initialization",
  "113": "Termination after termination",
  "122": "Retrieve data before initialization",
  "132": "Store data before initialization",
  "142": "Commit before initialization",
  "201": "General argument error",
};

const emptySnapshot = (): Scorm2004Snapshot => ({
  completionStatus: "not attempted",
  successStatus: "unknown",
  progressPercent: 0,
  location: "",
  updatedAt: null,
});

const loadStoredState = (storageKey: string): StoredScormState | null => {
  if (typeof window === "undefined") return null;
  try {
    const raw = window.localStorage.getItem(storageKey);
    return raw ? JSON.parse(raw) as StoredScormState : null;
  } catch {
    return null;
  }
};

const snapshotFromState = (state: StoredScormState | null): Scorm2004Snapshot => {
  if (!state) return emptySnapshot();
  const rawProgress = Number.parseFloat(state.values["cmi.progress_measure"] ?? "0");
  const completed = state.values["cmi.completion_status"] === "completed";
  const passed = state.values["cmi.success_status"] === "passed";
  const progressPercent = completed || passed
    ? 100
    : Math.round(Math.max(0, Math.min(1, Number.isFinite(rawProgress) ? rawProgress : 0)) * 100);
  return {
    completionStatus: state.values["cmi.completion_status"] ?? "not attempted",
    successStatus: state.values["cmi.success_status"] ?? "unknown",
    progressPercent,
    location: state.values["cmi.location"] ?? "",
    updatedAt: state.updatedAt ?? null,
  };
};

export const readScorm2004Snapshot = (storageKey: string) => snapshotFromState(loadStoredState(storageKey));

export function createScorm2004Runtime({ storageKey, learnerId, learnerName, onCommit }: RuntimeOptions) {
  const stored = loadStoredState(storageKey);
  let values: Scorm2004Values = {
    "cmi._version": "1.0",
    "cmi.learner_id": learnerId,
    "cmi.learner_name": learnerName,
    "cmi.mode": "normal",
    "cmi.credit": "credit",
    "cmi.completion_status": "not attempted",
    "cmi.success_status": "unknown",
    "cmi.progress_measure": "0",
    "cmi.location": "",
    "cmi.suspend_data": "",
    "cmi.total_time": "PT0H0M0S",
    ...stored?.values,
    // cmi.entry describes the new launch, not the value saved by a previous one.
    "cmi.entry": stored ? "resume" : "ab-initio",
  };
  let initialized = false;
  let terminated = false;
  let lastError = "0";

  const setError = (code: string) => {
    lastError = code;
    return "false" as const;
  };

  const persist = () => {
    const state: StoredScormState = { values, updatedAt: new Date().toISOString() };
    try {
      window.localStorage.setItem(storageKey, JSON.stringify(state));
    } catch {
      lastError = "101";
      return false;
    }
    const snapshot = snapshotFromState(state);
    onCommit?.(snapshot);
    window.dispatchEvent(new CustomEvent("biophlo:scorm-commit", { detail: snapshot }));
    return true;
  };

  const api: Scorm2004Api = {
    Initialize(parameter) {
      if (parameter !== "") return setError("201");
      if (initialized) return setError("103");
      if (terminated) return setError("102");
      initialized = true;
      lastError = "0";
      return "true";
    },
    Terminate(parameter) {
      if (parameter !== "") return setError("201");
      if (!initialized) return setError("112");
      if (terminated) return setError("113");
      if (!persist()) return "false";
      terminated = true;
      initialized = false;
      lastError = "0";
      return "true";
    },
    GetValue(element) {
      if (!initialized) {
        lastError = "122";
        return "";
      }
      if (!element) {
        lastError = "201";
        return "";
      }
      lastError = "0";
      if (element.endsWith("._count")) return values[element] ?? "0";
      if (element.endsWith("._children")) return values[element] ?? "";
      return values[element] ?? "";
    },
    SetValue(element, value) {
      if (!initialized) return setError("132");
      if (!element) return setError("201");
      values = { ...values, [element]: String(value) };
      lastError = "0";
      return "true";
    },
    Commit(parameter) {
      if (parameter !== "") return setError("201");
      if (!initialized) return setError("142");
      if (!persist()) return "false";
      lastError = "0";
      return "true";
    },
    GetLastError() {
      return lastError;
    },
    GetErrorString(errorCode) {
      return ERROR_MESSAGES[errorCode] ?? "Unknown SCORM error";
    },
    GetDiagnostic(errorCode) {
      const code = errorCode || lastError;
      return ERROR_MESSAGES[code] ?? `Unknown SCORM error ${code}`;
    },
  };

  return { api, getSnapshot: () => snapshotFromState({ values, updatedAt: new Date().toISOString() }) };
}
