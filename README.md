# Fryline

A management system for UK fast food brands. One installation serves many brands (tenants), each with its own shops, staff, stock, tills, kitchen screens and online ordering.

| Who | Where they log in | What they do |
|---|---|---|
| Anyone | `/` | Front page with one-click demo logins and a guide |
| Platform owner | `/god/login` | Brands, plans, domains |
| Super Admin | `/{brand}/login` | Shops, staff, taxes, suppliers, purchases, stock transfers, reports, storefront design, promo codes, loyalty points, reviews |
| Shop Admin | `/{brand}/login` | Menu, recipes, stock, wastage, discounts, opening hours, delivery areas |
| Cashier | `/{brand}/login` | Till (also works offline) and online orders |
| Kitchen | `/{brand}/login` | Kitchen screen |
| Driver | `/{brand}/login` | Their deliveries, on a phone |
| Customer | `/{brand}` | Order online, with or without an account |

Built with Laravel 12, Livewire 3 with Volt, MySQL and the Herozi Bootstrap 5 template.

## Run it on your computer

You need PHP 8.2 or newer, Composer and MySQL 8 or newer.

```
composer install
cp .env.example .env
php artisan key:generate
```

Create an empty database called `usfms`, check the `DB_` lines in `.env`, then:

```
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

`--seed` adds a demo brand at `/burger-craft-uk`. It has 2 shops, 63 products with recipes, 65 ingredients from 7 suppliers, and a week of purchases, deliveries and sales. Every demo password is `password`. The front page at `/` opens each of these logins with one click, except the platform owner's.

To undo everything visitors changed in the demo, press **Reset demo** on the Tenants page in GOD Mode, or run `php artisan usfms:demo`. Other brands are not touched.

| Demo login | Role |
|---|---|
| `god@platform.co.uk` | Platform owner, at `/god/login` |
| `owner@burgercraft.co.uk` | Super Admin |
| `camden.admin@burgercraft.co.uk`, `manchester.admin@burgercraft.co.uk` | Shop Admin, till PINs 9001 and 9002 |
| `camden.cashier@burgercraft.co.uk`, `manchester.cashier@burgercraft.co.uk` | Cashier, till PINs 1001 and 1002 |
| `camden.kitchen@burgercraft.co.uk` | Kitchen |
| `camden.driver@burgercraft.co.uk` | Driver |
| `mia@example.com` | Customer, at `/burger-craft-uk/account/login` |

On your computer, card payments and couriers are simulated until a brand enters its own keys, and emails are written to `storage/logs/laravel.log`.

## Tests

The tests use their own MySQL database, `usfms_testing`.

```
php artisan test
```

## More

- [Going live](docs/DEPLOYMENT.md): server, domains, email, map and payment keys
- [Decisions](docs/DECISIONS.md): what was agreed and how it works
- [API](docs/API.md): the interface for Fryline POS and the later apps
