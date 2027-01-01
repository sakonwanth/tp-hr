'use strict';
(() => {
  const network = document.getElementById('network');
  const check = document.getElementById('check');
  function update() {
    network.textContent = navigator.onLine ? 'ออนไลน์ (ยังไม่ยืนยันเซิร์ฟเวอร์)' : 'ออฟไลน์';
  }
  check.addEventListener('click', update);
  window.addEventListener('online', update);
  window.addEventListener('offline', update);
  update();
})();
