UNIVERSAL E-COMMERCE (PHP + MySQL) - DEPLOY TO HOSTING
=======================================================

One shop per website. The shop owner fills everything from the admin panel:
products, text, images, colours, menus, delivery and API keys. No code edits.

WHAT YOU NEED ON THE HOST
  - PHP 8.1 or newer with: pdo_mysql, openssl, mbstring, curl, json, fileinfo
  - MySQL (InnoDB, utf8mb4) or MariaDB
  - Apache with mod_rewrite (an .htaccess is included). No Node.js, no SSH,
    no Composer, no cron required to run the shop.

FOLDERS IN THIS ZIP
  public_html/   the web root: storefront, /api/, /admin/, /install/, /uploads/
  private/       application code; put it ABOVE the web root if the host allows
This zip contains only what the server runs. The React source of the admin
panel, the test suite and the docs are in the separate info zip.

UPLOAD WITH cPANEL / FILE MANAGER
  1. In File Manager, open the folder your domain points to (usually
     public_html, or public_html/<subfolder> for an addon domain).
  2. Upload this zip there and use "Extract". You get a folder
     universal-ecommerce/ containing public_html/ and private/.
  3. Move the CONTENTS of universal-ecommerce/public_html/ into the domain
     folder (so index.php, .htaccess, api/, admin/, install/ sit directly in
     it). In File Manager: select the files, "Move", target the domain folder.
  4. Move universal-ecommerce/private/ one level above the domain folder
     (so it sits next to public_html). If the host does not allow that, move
     private/ inside the domain folder: its own .htaccess blocks web access.
  5. Delete the now-empty universal-ecommerce/ folder and the uploaded zip.
  With SSH instead: unzip, then mv universal-ecommerce/public_html/* . and
  mv universal-ecommerce/private .. (adjust to your layout).

PERMISSIONS
  6. Make writable: private/storage and its logs, sessions and cache
     subfolders (usually chmod 755, or 775 when PHP runs as another user).
     private/ itself must be writable only while installing, so the installer
     can create private/.env. Set it back to 755 afterwards if you like.

INSTALL (about 10 minutes)
  7. Create an empty MySQL database and note the host, port, name, user,
     password (in cPanel: MySQL Databases; also add the user to the database
     with ALL PRIVILEGES).
  8. Open https://your-shop.example/install/ in a browser and follow the
     steps: requirements -> database -> owner account -> finish. It writes
     private/.env, generates APP_KEY, creates all tables and the owner login.
  9. Sign in at https://your-shop.example/admin/ with the owner account.
 10. First steps in the admin: Settings (shop name, email, logo, timezone,
     delivery charges and areas), Payments (cash on delivery, bKash, Nagad),
     Notifications (Telegram, SMTP email, WhatsApp, Messenger), Appearance
     (look, menus), then add products and pages.
 11. Delete the /install/ folder after finishing (it also locks itself).
 12. Turn on HTTPS and, if the host offers it, enable Force HTTPS redirect.

CHECKLIST AFTER DEPLOY
  - /install/ returns "already installed" or 404 after you delete it.
  - https://your-shop.example/robots.txt and /sitemap.xml load.
  - A test order with cash on delivery reaches Admin -> Orders.
  - Admin -> Settings -> Notifications "Send test" reaches your Telegram bot
    or inbox once real credentials are saved.
  - private/.env is not downloadable: open https://your-shop.example/../private/.env
    (the .htaccess must answer 403).

MORE
  docs/INSTALL.md          full install, upgrade, backup and troubleshooting guide
  docs/00-PROJECT-BRIEF.md the project brief
  docs/FINAL-REPORT.md     what was checked, what was not, and the file layout
  private/bin/migrate.php  applies database changes after an upgrade (if PHP CLI exists)
