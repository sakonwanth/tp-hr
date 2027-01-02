# TP-HR Staging Installer v1 — สำหรับผู้ดูแลโฮสต์

**สถานะ:** ชุดติดตั้งเฉพาะ Staging ที่ผ่านการทดสอบในสภาพแวดล้อมทดสอบ ไม่ใช่แอป Production และยังไม่ได้ติดตั้งบน Plesk จริง ข้อมูลทั้งหมดเป็นข้อมูลจำลอง ห้ามคัดลอกฐานข้อมูลหรือรหัสผ่าน Production

## ตำแหน่งและขอบเขต

- แผงควบคุม: https://tp-asset.com:8443
- HR Staging: https://hr-staging.tp-asset.com
- CRM Staging: https://crm-staging.tp-asset.com
- ผู้ใช้ระบบปฏิบัติการ Plesk: `tphrstaging` เท่านั้น
- ฐานข้อมูลและผู้ใช้: `tphrstaging` / `tphrstaging@localhost` (MariaDB 10.11, local-only)
- PHP CLI 8.4 และ pdo_mysql, Python 3, MariaDB/MySQL client
- การนำเข้าสำเร็จเมื่อพบ 44 ตาราง, 2 views, marker core-v1, ผู้ใช้จำลองปิดใช้งาน 4 บัญชี, ไม่มี external identity, API key, CRM settings หรือการแจ้งเตือนจริง

## ติดตั้งโดยผู้ดูแลโฮสต์ผ่าน Terminal ที่ได้รับอนุญาต

1. ตรวจสอบว่า session เป็นของ **ผู้ใช้ staging OS tphrstaging ไม่ใช่ root/admin** และอยู่ใน webspace ของ hr-staging เท่านั้น ตรวจสอบแยกโฟลเดอร์และสิทธิ์จาก Production
2. เก็บและแตก ZIP ในพื้นที่ส่วนตัวของ webspace นอก `httpdocs` และ `crm-staging.tp-asset.com` (ห้ามแตกเข้าเว็บรูท)
3. เข้า directory ที่มี `install.py` และสั่ง:

       python3 install.py check

   กรอกรหัสผ่าน DB ของบัญชี **tphrstaging เท่านั้น** ใน Terminal ที่มีการซ่อนรหัสผ่าน ห้ามส่งรหัสผ่านในแชทหรือ GitHub โปรแกรมตรวจสอบ checksum, OS user, ขอบเขตสิทธิ์ฐานข้อมูล, DB ว่างหรือ core-v1 ที่ติดตั้งครบ, เป้าหมายไฟล์และ PHP 8.4 ไม่แก้ไขฐานข้อมูล

4. เมื่อ PASS สั่ง:

       python3 install.py install

   กรอกรหัสผ่าน DB ของ Staging และพิมพ์ข้อความยืนยันตามหน้าจอ `INSTALL tphrstaging` โปรแกรมนำเข้าเฉพาะ SQL ที่มี SHA-256 ตรงกับผลทดสอบ (หาก core-v1 ติดตั้งครบแล้วจะไม่นำเข้าซ้ำ) ตรวจสอบผล สร้างไฟล์ private โหมด 600, session และ rate-limit directory โหมด 700 แล้วติดตั้งเพียง `login.php` กับ `pilot.css` ใน HR Staging โดยค่า `pilot_enabled=0` ตั้งแต่เริ่ม ไม่ลบหรือแทนที่ไฟล์เดิม ไม่แตะหน้า Maintenance และไม่เปิด Login

   หากขึ้น STOP หรือ import ไม่สมบูรณ์ ห้ามรันซ้ำ/ลบตารางโดยเดา ห้ามใช้ root database credential แทน หยุดและให้ผู้ดูแลตรวจสอบสถานะเฉพาะ staging ก่อน

5. ตรวจสอบใน Plesk: ฐานข้อมูล `tphrstaging`; ไม่ควรมีการเปลี่ยนแปลงบน `hr.tp-asset.com` หรือ `crm.tp-asset.com` ที่ใช้จริง

## กรณีใช้ Plesk บน iPhone (ไม่มี Terminal)

ให้ผู้ดูแลเปิด https://tp-asset.com:8443 → hr-staging.tp-asset.com → Databases → tphrstaging → Web Admin. ยืนยันว่าบัญชี DB เฉพาะ staging และไม่มีตารางก่อนเลือก Import → schema.sql (UTF-8, SQL, ไม่ skip query และเปิด foreign-key checks) → Import. ห้ามเลือก production DB. หากพบ error หยุดและแจ้งผล อย่านำเข้าซ้ำ

การ Import อย่างเดียวไม่ติดตั้งไฟล์ Pilot; ให้ผู้ดูแลดำเนินการสคริปต์ด้านบนต่อ โปรแกรมจะตรวจสอบว่า core-v1 ครบจริงก่อนติดตั้งโดยไม่ Import ซ้ำ

## เปิดใช้งานเฉพาะผู้ทดสอบ (แยกขั้นตอนจากการติดตั้ง)

หลังตรวจสอบการแยก filesystem และฐานข้อมูลเสร็จ ให้ผู้ดูแลกำหนด webserver authentication สำหรับหน้า Pilot โดย server variable REMOTE_USER ต้องเป็น `tphr-pilot-tester` ที่ผ่านการยืนยันจริง ต้องทดสอบ HTTPS, การป้องกันการเข้าถึงโดยไม่ผ่าน authentication และไม่มีการเปิดไฟล์ private ให้ดาวน์โหลด หาก PHP-FPM ไม่ได้ REMOTE_USER ที่เชื่อถือได้ ห้ามลดหรือลบ gate

ตรวจสอบจาก directory home ของ staging:

    /opt/plesk/php/8.4/bin/php tphr-pilot-private/fixture.php verify

ขณะ `pilot_enabled=0` ผู้ดูแลสามารถสร้างรหัสผ่านสุ่มใหม่สำหรับบัญชีจำลอง TP (901) และ KP (902) ด้วยคำสั่ง `fixture.php activate 901` / `fixture.php activate 902` โดยส่งรหัสผ่านผ่าน stdin จาก Terminal ที่ปลอดภัยเท่านั้น (ไม่มีค่าเริ่มต้น, ห้ามเก็บใน chat, command argument หรือ log) ให้ตรวจสอบทุกข้อก่อนตั้ง `pilot_enabled=1` ใน private-config.ini. บัญชี Manager และ HR คงปิดใช้งาน

URL ทดสอบหลังผ่าน gate: https://hr-staging.tp-asset.com/login.php

หากต้องปิดระบบ ให้ตั้ง `pilot_enabled=0` และใช้ `fixture.php disable 901` / `fixture.php disable 902` สำหรับบัญชีจำลองที่เคยเปิด ไม่มีการลบข้อมูลหรือแก้ Production

## ข้อจำกัด
นี่คือชุดต้นแบบเฉพาะ Staging ที่อ่านข้อมูลจำลองประวัติลงเวลา ลา และเอกสารของบัญชีตนเอง ใช้ Auth จริงของ TP-HR ตาม source ที่ทดสอบแล้ว ไม่ใช่การเปิดระบบ HR/CRM เต็มรูปแบบ การลงเวลาจริง คำขอลา อนุมัติ เงินเดือน การเงิน SSO, push, การส่งแจ้งเตือน และ App Store/Google Play ยังต้องพัฒนาและทดสอบเพิ่มเติม การรับประกันผลจริงขึ้นกับการตรวจสอบ Plesk/PHP-FPM และอุปกรณ์จริง ห้ามเปลี่ยนเส้นทางไป Production
