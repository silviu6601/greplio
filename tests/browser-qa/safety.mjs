/**
 * Central browser-QA external-action safety matrix.
 *
 * Defaults are DENY for every real external write. A task may explicitly
 * enable a specific action for a run (e.g. `--publish`), never by default.
 */
export const SAFETY = Object.freeze({
  baseOriginsAllowed: Object.freeze(['https://dev.greplio.com']),

  external: Object.freeze({
    // Enabled only when the runner is invoked with --publish after the demo
    // destination has been verified through the strict resolver.
    googlePostPublication: false,
    bundleMediaUpload: false,
    bundlePostCreate: false,

    reviewReplyPublication: false,
    reviewRequestSend: false,
    teamSms: false,
    externalEmail: false,
    invitation: false,
    googleProfileEdit: false,
    subscriptionChange: false,
    payment: false,
    clientDataDeletion: false,
  }),

  ai: Object.freeze({
    textCallsMax: 2,
    imageCallsMax: 2,
  }),
});

export function allowGooglePostPilot() {
  return {
    ...SAFETY,
    external: {
      ...SAFETY.external,
      googlePostPublication: true,
      bundleMediaUpload: true,
      bundlePostCreate: true,
    },
  };
}
