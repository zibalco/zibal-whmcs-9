# ماژول پرداخت زیبال برای WHMCS 9 فارسی

این نسخه برای ساختار Payment Gateway در WHMCS 9 به‌روزرسانی شده است و callback پرداخت در مسیر استاندارد WHMCS قرار دارد.

## نصب

1. پوشه `modules` را در روت WHMCS آپلود یا جایگزین کنید.
2. از مدیریت WHMCS وارد مسیر `Apps & Integrations` شوید.
3. از بخش `Browse`، دسته `Payments` را انتخاب کنید.
4. ماژول `Zibal` را فعال کنید.
5. از بخش مدیریت درگاه‌ها، تنظیمات ماژول را باز کنید.
6. مرچنت کد زیبال را در گزینه `کد درگاه (مرچنت)` وارد کنید.
7. نوع ارز را متناسب با واحد فاکتورهای WHMCS روی `ریال` یا `تومان` تنظیم کنید.

## مسیرهای ماژول

- فایل اصلی درگاه: `modules/gateways/zibal.php`
- فایل callback: `modules/gateways/callback/zibal.php`

## اگر درگاه در مدیریت WHMCS دیده نشد

این ماژول `Payment Gateway` است و در صفحه Addons یعنی `configaddonmods.php` نمایش داده نمی‌شود.

برای فعال‌سازی از یکی از مسیرهای زیر استفاده کنید:

- `System Settings > Payment Gateways`
- `Apps & Integrations > Browse > Payments`
- آدرس مستقیم مدیریت: `admin/configgateways.php`

در صفحه درگاه‌ها مطمئن شوید فقط تب درگاه‌های فعال را نمی‌بینید. باید بخش `All Payment Gateways` یا لیست درگاه‌های قابل فعال‌سازی را باز کنید و `Zibal` را جست‌وجو کنید.

اگر باز هم نمایش داده نشد:

1. مطمئن شوید فایل‌ها دقیقاً در روت واقعی WHMCS قرار گرفته‌اند، نه صرفاً روت هاست:
   - `public_html/modules/gateways/zibal.php`
   - `public_html/modules/gateways/callback/zibal.php`
2. اگر WHMCS داخل پوشه‌ای مثل `billing` یا `clients` نصب شده، مسیر درست همان پوشه است:
   - `public_html/billing/modules/gateways/zibal.php`
   - `public_html/billing/modules/gateways/callback/zibal.php`
3. permission پیشنهادی فایل‌ها `0644` و پوشه‌ها `0755` است.
4. نام فایل باید دقیقاً `zibal.php` با حروف کوچک باشد.
5. در WHMCS مسیر `Utilities > Logs > Activity Log` را بررسی کنید. اگر هنگام باز کردن صفحه درگاه‌ها خطای PHP ثبت شده باشد، WHMCS ممکن است ماژول را نمایش ندهد.

## نکات نسخه 9

- callback پرداخت با `checkCbInvoiceID` و `checkCbTransID` اعتبارسنجی می‌شود تا پرداخت تکراری ثبت نشود.
- ارتباط با API زیبال دارای timeout و بررسی خطای JSON/cURL است.
- شماره موبایل مشتری برای فرمت‌های `09...`، `+98...`، `0098...` و `98...` نرمال‌سازی می‌شود.
- گزینه دریافت کارمزد از مشتری به تنظیمات ماژول اضافه شده است.
