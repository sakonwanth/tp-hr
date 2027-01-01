'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {makeConfig, STAGING_ORIGIN, STAGING_CRM_HOST} = require('../scripts/mobile-config.cjs');
const read = file => fs.readFileSync(path.join(__dirname,'..',file),'utf8');

test('local build defaults to bundled assets, no external navigation', () => {
  const config=makeConfig({});
  assert.equal(config.appId,'com.tpasset.tphr.pilot');
  assert.equal(config.webDir,'www');
  assert.equal(config.server.url,undefined);
  assert.equal(config.server.allowNavigation,undefined);
  assert.equal(config.server.errorPath,'index.html');
  assert.equal(config.server.cleartext,false);
  assert.equal(config.android.allowMixedContent,false);
  assert.equal(config.android.webContentsDebuggingEnabled,false);
  assert.equal(config.ios.webContentsDebuggingEnabled,false);
});

test('staging profile only accepts the exact HTTPS HR login URL',()=>{
  const config=makeConfig({TPHR_MOBILE_PROFILE:'staging',TPHR_MOBILE_STAGING_URL:STAGING_ORIGIN+'/login.php'});
  assert.equal(config.server.url,STAGING_ORIGIN+'/login.php');
  assert.deepEqual(config.server.allowNavigation,[new URL(STAGING_ORIGIN).hostname,STAGING_CRM_HOST]);
  assert.ok(!config.server.allowNavigation.some(host=>host.includes('*')||host==='hr.tp-asset.com'||host==='crm.tp-asset.com'));
});

for(const target of [undefined,'http://hr-staging.tp-asset.com/login.php','https://hr.tp-asset.com/login.php','https://crm.tp-asset.com/login.php','https://hr-staging.tp-asset.com.evil.test/login.php','https://hr-staging.tp-asset.com@evil.test/login.php',STAGING_ORIGIN+'/login.php?token=abc',STAGING_ORIGIN+'/login.php#x',STAGING_ORIGIN+':8443/login.php',STAGING_ORIGIN+'/other']) {
  test('staging rejects invalid endpoint '+String(target),()=>{
    assert.throws(()=>makeConfig({TPHR_MOBILE_PROFILE:'staging',TPHR_MOBILE_STAGING_URL:target}),/explicitly use/);
  });
}

test('production and unknown profiles are rejected',()=>{
  for(const profile of ['production','prod','release','custom']) assert.throws(()=>makeConfig({TPHR_MOBILE_PROFILE:profile}),/production is intentionally disabled/);
});

test('staging URL cannot silently change a local build',()=>{
  assert.throws(()=>makeConfig({TPHR_MOBILE_STAGING_URL:STAGING_ORIGIN+'/login.php'}),/Set TPHR_MOBILE_PROFILE/);
});

test('both native projects have separate pilot identity and version',()=>{
  const manifest=read('android/app/src/main/AndroidManifest.xml');
  const gradle=read('android/app/build.gradle');
  const info=read('ios/App/App/Info.plist');
  const pbx=read('ios/App/App.xcodeproj/project.pbxproj');
  assert.match(gradle,/applicationId "com\.tpasset\.tphr\.pilot"/);
  assert.match(gradle,/versionName "0\.1\.0"/);
  assert.equal((pbx.match(/PRODUCT_BUNDLE_IDENTIFIER = com\.tpasset\.tphr\.pilot;/g)||[]).length,2);
  assert.equal((pbx.match(/MARKETING_VERSION = 0\.1\.0;/g)||[]).length,2);
  assert.match(info,/<string>TP-HR Pilot<\/string>/);
  assert.match(manifest,/android:allowBackup="false"/);
  assert.match(manifest,/android:usesCleartextTraffic="false"/);
});

test('camera and foreground location permissions are explicit, not background tracking',()=>{
  const manifest=read('android/app/src/main/AndroidManifest.xml');
  const info=read('ios/App/App/Info.plist');
  for(const name of ['CAMERA','ACCESS_COARSE_LOCATION','ACCESS_FINE_LOCATION']) assert.match(manifest,new RegExp('android.permission.'+name));
  assert.doesNotMatch(manifest,/ACCESS_BACKGROUND_LOCATION|RECORD_AUDIO/);
  assert.match(info,/NSCameraUsageDescription/);
  assert.match(info,/NSLocationWhenInUseUsageDescription/);
  assert.doesNotMatch(info,/NSLocationAlways|NSMicrophoneUsageDescription/);
});

test('local screen is explicit, accessible, self-contained; no credentials/data requests',()=>{
  const html=read('www/index.html');
  const css=read('www/pilot.css');
  const js=read('www/pilot.js');
  assert.match(html,/รุ่นทดสอบ/);
  assert.match(html,/ยังไม่ได้เชื่อมต่อระบบ HR/);
  assert.match(html,/aria-live="polite"/);
  assert.match(html,/connect-src 'none'/);
  assert.match(css,/min-height:48px/);
  assert.match(css,/safe-area-inset-bottom/);
  assert.match(js,/navigator\.onLine/);
  assert.doesNotMatch(js,/fetch\(|XMLHttpRequest|localStorage|sessionStorage|api.?key/i);
});

test('Capacitor dependency versions are pinned and locked',()=>{
  const pkg=JSON.parse(read('package.json'));
  const lock=JSON.parse(read('package-lock.json'));
  assert.equal(pkg.version,'0.1.0');
  for(const name of ['@capacitor/core','@capacitor/android','@capacitor/ios','@capacitor/cli']){
    assert.equal(pkg.dependencies[name]||pkg.devDependencies[name],'8.5.0');
    assert.equal(lock.packages['node_modules/'+name].version,'8.5.0');
  }
});

test('signed release commands cannot accidentally ship the pilot',()=>{
  const pkg=JSON.parse(read('package.json'));
  assert.equal(pkg.scripts.archive,'node scripts/block-release.cjs');
  assert.equal(pkg.scripts['export:adhoc'],'node scripts/block-release.cjs');
  const result=require('node:child_process').spawnSync(process.execPath,['scripts/block-release.cjs'],{cwd:path.join(__dirname,'..')});
  assert.equal(result.status,1);
});

test('network status updates at launch, on network events and on user request',()=>{
  const vm=require('node:vm');
  const network={textContent:''};
  const events={};
  const nav={onLine:true};
  const button={addEventListener(type, callback){events[type]=callback;}};
  const win={addEventListener(type,callback){events[type]=callback;}};
  vm.runInNewContext(read('www/pilot.js'),{
    navigator:nav,
    document:{getElementById(id){return id==='network'?network:button;}},
    window:win,
  });
  assert.match(network.textContent,/ออนไลน์/);
  nav.onLine=false; events.offline(); assert.equal(network.textContent,'ออฟไลน์');
  nav.onLine=true; events.online(); assert.match(network.textContent,/ออนไลน์/);
  nav.onLine=false; events.click(); assert.equal(network.textContent,'ออฟไลน์');
});

test('app icon and local shell assets exist',()=>{
  for(const file of ['www/index.html','www/pilot.css','www/pilot.js','www/app-icon.svg','android/gradle/wrapper/gradle-wrapper.jar','android/app/src/main/res/mipmap-mdpi/ic_launcher.png','android/app/src/main/res/mipmap-xxxhdpi/ic_launcher_foreground.png']){
    assert.ok(fs.statSync(path.join(__dirname,'..',file)).size>0,file);
  }
});
