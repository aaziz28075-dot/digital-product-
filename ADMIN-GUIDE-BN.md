# Learnly সাইট — মালিকের বাংলা গাইড

সাইট: **https://something.yourstore247.com**
অ্যাডমিন: **https://something.yourstore247.com/admin/**

## প্রথমবার অ্যাডমিন তৈরি (শুধু একবার)

1. hPanel → File Manager → `something.yourstore247.com`-এর ফোল্ডারে যান: `domains/yourstore247.com/public_html/something/private/`
2. `config.php` ফাইলটি খুলুন। সেখানে `setup_key` লেখা আছে — সেটা কপি করুন। (এই key টা কারো সাথে শেয়ার করবেন না, চ্যাটেও লিখবেন না।)
3. ব্রাউজারে `/admin/` খুলুন → setup key দিন → আপনার admin email + নিজের পছন্দের password দিন (কমপক্ষে ১০ অক্ষর)।
4. এবার সেই email/password দিয়ে login করুন।

## প্রতিদিনের কাজ

- **Dashboard:** প্রোডাক্ট/অর্ডারের সংখ্যা, আয় (INR ও USD আলাদা), অপেক্ষমাণ UPI।
- **Products:** নতুন প্রোডাক্ট যোগ, দাম (INR ও USD আলাদা করে দিন), status — `published` (বিক্রি চালু), `soon` (শীঘ্রই আসছে + Notify me), `draft` (লুকানো)।
  - ছবি: Thumbnail 1:1 আর Full image 16:9 — আলাদা দুটো ফাইল আপলোড করুন, crop হবে না।
  - Free sample: চাইলে sample ছবি আপলোড করুন, প্রোডাক্ট পেজে "Free sample" বাটন দেখাবে।
  - Download file: আসল ফাইল (zip/pdf ইত্যাদি) আপলোড করুন। ক্রেতা শুধু paid হলে পাবে।
- **Orders:** ক্রেতা, email, phone, প্রোডাক্ট, টাকা, পদ্ধতি, ট্রানজ্যাকশন আইডি/UTR, তারিখ। UPI অর্ডারে **Approve** দিলে ক্রেতা ইমেইলে ডাউনলোড লিংক পাবেন; **Reject** দিলে তাকেও ইমেইল যাবে। Paid অর্ডারে **Resend link** দিলে লিংক আবার পাঠানো যাবে।
- **Pages:** About, Contact, Refund, Privacy, Terms — এখান থেকে লেখা বদলান।
- **Settings:** পেমেন্ট চালু/বন্ধ, test/live, UPI ID ও QR, Razorpay/PayPal key, SMTP email, ডাউনলোড লিংকের মেয়াদ (ডিফল্ট ৭ দিন, ৫ বার)।

## পেমেন্ট চালু করতে যা লাগবে (আপনার কাজ)

- **পার্সোনাল UPI:** Settings-এ আপনার UPI ID বসান, চাইলে QR আপলোড করুন। ব্যস, চলবে।
- **Razorpay:** razorpay.com-এ account খুলে KYC করুন (PAN + ব্যাংক অ্যাকাউন্ট; CKYC থাকলে দ্রুত হয়, না হলে DigiLocker/Video KYC)। Account activate হলে Settings-এ Key ID ও Secret বসান। Webhook URL: `https://something.yourstore247.com/api.php?action=webhook-razorpay` (event: payment.captured)। Live key পেতে Razorpay আপনার website-এর About/Contact/Pricing/Terms/Privacy/Refund পেজ দেখতে চাইবে — এগুলো সাইটে তৈরি আছে।
- **PayPal:** paypal.com/business-এ account খুলে App বানান, Client ID ও Secret Settings-এ বসান। Webhook URL: `https://something.yourstore247.com/api.php?action=webhook-paypal` (event: PAYMENT.CAPTURE.COMPLETED)।
- প্রথমে **test mode** দিয়ে টেস্ট করুন, সব ঠিক হলে Settings থেকে **live** করুন।

## Email (SMTP) সেট করা

Settings → Email/SMTP-তে আপনার mailbox-এর host, port (465 SSL), user, password দিন। এটা না দিলে অর্ডারের ইমেইল নাও যেতে পারে। 2FA (email OTP) চালু করতেও SMTP লাগবে — আগে SMTP ঠিক করে test করুন, তারপর 2FA on করুন।

## নিরাপত্তা মনে রাখবেন

- Admin password শক্তিশালী রাখুন, কারো সাথে শেয়ার করবেন না।
- Gateway key / SMTP password শুধু admin panel-এ বসান — চ্যাটে বা GitHub-এ কখনো লিখবেন না।
- প্রোডাক্ট ফাইল ও config সাইটের private জায়গায় থাকে, public-এ সবার জন্য খোলা নয়। Deploy হলেও আপলোড করা ডাটা মুছবে না।
- Repo-তে push করলেই auto-deploy হয় — শুধু `digital-product-` repo-তেই কাজ হয়, অন্য সাইটের repo-তে হাত দেওয়া হয় না।
