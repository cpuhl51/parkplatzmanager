# Parkplatzmanager

Free web app for sharing, booking and requesting parking spaces within a residential community.
Each community runs it on its **own** web space; the data is stored only there. The app is available in German and English.

[Deutsche Anleitung](README.md)

## Installation (once, by the admin)

**You need:** PHP 8.1+ (`pdo_mysql`, `mbstring`; `openssl` and `curl` for notifications), a MySQL/MariaDB database,
an SSL certificate (https only) and Apache with `.htaccess` (on other servers, block `inc/` and `*.md` yourself).

1. Download via **Code → Download ZIP** and unpack.
2. Create an empty database at your host.
3. Upload **all** files by FTP, including the hidden `.htaccess` files (main folder and `inc`).
4. Open `https://your-address/install.php?lang=en` and fill in the form.
5. Note the **admin code** (shown only once) and sign in.
6. Check: `https://your-address/inc/lib.php` must show "Forbidden" (403).

Then, under **Administration**: assign your own space by tapping your name, add users (any number per space) and share
their invitations. Optionally upload a site map and drag each number onto its space. A second admin is recommended.

## Using the app

- **Sign in:** open the invitation link or enter the code (14 days, up to 5 devices).
  iPhone: in Safari tap Share → "Add to Home Screen" and sign in there again. Android: menu → "Install app".
- **Colours:** green = released, red = taken, orange = unknown (not released).
- **Release your space:** "Release my space", choose days and hours. Withdrawing a release cancels other people's
  bookings in that period and notifies them.
- **Book or ask:** tap a space or "Book a space" and choose the period. Free spaces can be booked at once (up to 31 days);
  otherwise ask the owner or everyone. Requests and replies can include a message.
- **Calendar** shows the week per space; **My entries** lists your bookings, releases and requests.
- **Notifications:** turn them on per device under Settings (iPhone: iOS 16.4+, Home Screen app only).

## Running it

- **Update:** overwrite all files, but keep `inc/config.php` (it holds your database password; never publish it).
- **Backup:** the database and `inc/config.php`.
- **A space was sold:** Administration → **Sold**, then add the new users.
- **No admin can sign in:** sign-in page → "Lost your code?" → admin recovery, using the database password.
- **Test copy:** install in a separate folder with a different table prefix.

## Privacy and licence

The operator is responsible for the data. The built-in privacy notice is a template to be reviewed, not legal advice.
No third-party libraries, ads or tracking. [MIT licence](LICENSE), no warranty.
Developed by [Christoph Puhl](https://www.puhl.ch), implemented with Claude.ai.
