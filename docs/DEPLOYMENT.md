# Going live

The examples use a VPS at `23.230.253.206`, the platform in the subfolder `/ufms`, and a brand on `burgerking.com`. Replace them with your own.

Production mode, a subfolder and a brand domain were each checked separately with PHP's built-in web server. The Nginx and Apache settings below have not been run on a real server yet, so check each address after setting them up.

## 1. What the server needs

- PHP 8.2 or newer (8.3 was used for testing) with `bcmath`, `curl`, `ctype`, `dom`, `fileinfo`, `mbstring`, `openssl` and `pdo_mysql`
- MySQL 8 or newer, Composer, and Nginx or Apache
- **A domain name with HTTPS for the platform itself.** An IP address is fine for a first look, but not for real use: offline tills, "Use my location", Apple Pay and Google Pay only work over HTTPS, and passwords would travel unprotected.

## 2. Install

```
git clone <your repository> /var/www/usfms
cd /var/www/usfms
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Edit `.env`:

| Setting | Value |
|---|---|
| `APP_ENV` | `production`. Anything else allows simulated card payments for every brand |
| `APP_DEBUG` | `false` |
| `APP_URL` | The platform's full address, such as `https://your-platform.co.uk/ufms` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | A MySQL user of its own, not `root` |
| `SESSION_SECURE_COOKIE` | `true` once HTTPS works |
| `LOG_LEVEL` | `warning` |
| `MAIL_...` | See step 6 |
| `MAP_TILE_URL`, `MAP_ATTRIBUTION` | See step 7 |
| `APP_NAME` | The product name on the front page and in GOD Mode, such as `Fryline` |
| `WHATSAPP_NUMBER` | Your WhatsApp number with its country code. Without it the front page has no WhatsApp button |

Then:

```
php artisan migrate --force
php artisan storage:link
php artisan usfms:owner
php artisan optimize
```

`usfms:owner` asks for the platform owner's email and password. Run it again if the password is lost. **Do not run `--seed` on a live server.** Its platform owner login has a public password, so the command refuses. The demo brand is set up separately, in step 3.

The web server must be able to write to `storage` and `bootstrap/cache`.

**Keep a copy of `APP_KEY` somewhere safe.** Brands' Stripe, Uber and Twilio keys are encrypted with it. If it changes, every brand has to enter them again.

## 3. The demo brand

The front page explains the system and lets visitors log in to a demo brand. Set the brand up once, either with **Set up demo brand** on the Tenants page in GOD Mode or with:

```
php artisan usfms:demo
```

The same button (now **Reset demo**) and command put it back to how it started. Nothing resets by itself, so do it before an important demonstration, and every week or so: the sample sales are from the six days before the last reset, and that day up to the reset. For the best first impression, reset it in the afternoon. It takes up to a minute and never touches other brands.

It is safe to run beside real brands. The demo always uses pretend card payments and couriers, sends no emails or texts, does not store payment keys, and its shared logins cannot be changed. To take the demo offline, suspend the brand on the Tenants page.

## 4. Web server

Only the `public` folder may be reachable from the internet, never the project folder.

The platform in the subfolder `/ufms`, with Nginx:

```
server {
    listen 443 ssl;
    server_name your-platform.co.uk;
    # ssl_certificate lines are added by certbot

    client_max_body_size 12m;

    location ^~ /ufms {
        alias /var/www/usfms/public;
        try_files $uri $uri/ @ufms;

        location ~ \.php$ {
            include fastcgi_params;
            fastcgi_param SCRIPT_FILENAME $request_filename;
            fastcgi_pass unix:/run/php/php8.3-fpm.sock;
            fastcgi_read_timeout 180s; # resetting the demo takes longer than other pages
        }
    }

    location @ufms {
        rewrite ^/ufms/?(.*)$ /ufms/index.php?/$1 last;
    }
}
```

A brand's own domain points straight at `public`:

```
server {
    listen 443 ssl;
    server_name burgerking.com www.burgerking.com;
    root /var/www/usfms/public;
    index index.php;
    client_max_body_size 12m;

    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
```

With Apache, use `Alias /ufms /var/www/usfms/public` for the platform and a `VirtualHost` with `DocumentRoot /var/www/usfms/public` for each brand, both with `AllowOverride All`. For the subfolder, add `RewriteBase /ufms` under `RewriteEngine On` in `public/.htaccess` only if pages other than the first give "Not found". That line would break the brands' own domains, so prefer to put it in the platform's `Directory` block.

## 5. The scheduler

One line in the server's crontab. Without it, orders nobody accepts are not closed and card reservations are not released.

```
* * * * * cd /var/www/usfms && php artisan schedule:run >> /dev/null 2>&1
```

## 6. Email

Customers get order updates and password links by email, so the server needs a sending service, such as Amazon SES, Postmark or Mailgun. Set `MAIL_MAILER=smtp` with the host, port, username and password from that service, and `MAIL_FROM_ADDRESS` to an address on a domain you verified there. The brand's name appears as the sender, and replies go to the brand.

## 7. Map

The shop finder uses OpenStreetMap's own images by default, which are not meant for busy sites. Make a free account with a provider such as MapTiler, restrict its key to your domains, and set `MAP_TILE_URL` and `MAP_ATTRIBUTION`. `.env.example` has an example.

## 8. Giving a brand its domain

1. The brand points its domain's DNS `A` record at your server.
2. Add the `server` block above, then get a certificate: `certbot --nginx -d burgerking.com -d www.burgerking.com`
3. In the GOD panel, edit the brand, enter the domain and turn on "Domain is live".

From then on `/ufms/burgerking` redirects to `burgerking.com`, which is the storefront, and all of the brand's logins are at `burgerking.com/login`. Turn "Domain is live" off to go back.

## 9. What each brand enters itself

In Settings, logged in as Super Admin:

| Service | Needed for | Webhook to add in that service |
|---|---|---|
| Stripe | Card, Apple Pay and Google Pay. One account for all branches, or several | Shown in Settings, one address per account. Then choose the account of each branch there. Apple Pay and Google Pay also need the domain registered in Stripe |
| Uber Direct | Couriers | Shown in Settings |
| Twilio | Text messages | None |

**Test each one with its own test keys first**: place an order, accept it, refund it, and reject one. The simulated versions used in development never talk to these companies.

## 10. Updating

```
php artisan down
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize
php artisan up
```

## 10. Backups

Back up the database and `storage/app/public` (logos and photos) every day, to another machine. Try restoring one before you need it.
