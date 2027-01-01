'use strict';

// Stage-only wrapper. server.url is for development; never ship this wrapper
// as an App Store/Play Store release. The default bundles only local UI.
const STAGING_ORIGIN = 'https://hr-staging.tp-asset.com';
const STAGING_CRM_HOST = 'crm-staging.tp-asset.com';

function makeConfig(env = process.env) {
  const profile = env.TPHR_MOBILE_PROFILE || 'local';
  if (!['local', 'staging'].includes(profile)) {
    throw new Error('TPHR_MOBILE_PROFILE must be local or staging; production is intentionally disabled.');
  }
  const server = { cleartext: false, errorPath: 'index.html' };
  if (profile === 'staging') {
    const target = env.TPHR_MOBILE_STAGING_URL;
    if (target !== STAGING_ORIGIN + '/login.php') {
      throw new Error('Staging must explicitly use ' + STAGING_ORIGIN + '/login.php');
    }
    server.url = target;
    // Only isolated HR/CRM staging hosts; do not admit production or wildcard hosts.
    server.allowNavigation = [new URL(STAGING_ORIGIN).hostname, STAGING_CRM_HOST];
  } else if (env.TPHR_MOBILE_STAGING_URL) {
    throw new Error('Set TPHR_MOBILE_PROFILE=staging to use TPHR_MOBILE_STAGING_URL.');
  }

  return {
    appId: 'com.tpasset.tphr.pilot',
    appName: 'TP-HR Pilot',
    webDir: 'www',
    server,
    android: {
      allowMixedContent: false,
      webContentsDebuggingEnabled: false,
      backgroundColor: '#0f172a',
    },
    ios: {
      contentInset: 'never',
      backgroundColor: '#0f172a',
      scrollEnabled: true,
      webContentsDebuggingEnabled: false,
    },
  };
}

module.exports = { makeConfig, STAGING_ORIGIN, STAGING_CRM_HOST };
