export default {
  "title": "Settings",
  "heading": "Module configuration",
  "dashboard": "Dashboard",
  "intro": "Only values can be edited. Modules own their definitions.",
  "load": "Refresh",
  "loading": "Loading…",
  "save": "Save",
  "saving": "Saving…",
  "saved": "Setting updated.",
  "empty": "No settings are defined.",
  "enabled": "Enabled",
  "disabled": "Disabled",
  "notSet": "Not configured",
  "secret": "Secret value hidden",
  "configured": "Already configured",
  "required": "Required",
  "optional": "Optional",
  "invalid": "Invalid value.",
  "forbidden": "Permission denied.",
  "session": "Session expired. Please sign in.",
  "committedWriteIncomplete": "Change saved, but an associated operation is incomplete. Check recovery before retrying.",
  "failure": "Cannot load or save settings.",
  "verifying": "Checking session…",
  "readOnly": "Set during installation · Read-only",
  "requiredSetting": "Required setting: {label}",
  "settingMetadata": {
    "title": "General settings",
    "maintenanceTitle": "Maintenance",
    "parameters": {
      "maintenance": {
        "label": "Maintenance mode",
        "description": "Temporarily restrict application access without changing technical deployment maintenance."
      }
    }
  }
} as const;
