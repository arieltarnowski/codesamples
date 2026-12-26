# Code samples

A few pieces of PHP taken from my own products, [klientwraca.pl](https://klientwraca.pl) (a CRM for service companies) and [odfachowca.pl](https://odfachowca.pl) (a job portal). Both repositories are private, so I pulled these parts out, cut them down to what is needed to read and run them, and translated the Polish messages into English.

| Sample | What it does |
| --- | --- |
| [`src/Inventory`](src/Inventory) | Stock levels in several warehouses. Every change leaves a movement, rows are locked while they change, and invoices, corrections and deletions move only the difference. |
| [`src/Signing`](src/Signing) | XAdES-BES signature in plain PHP (DOM and OpenSSL), used to log in to the Polish national e-invoicing system. Works with RSA and EC keys. |
| [`src/Security`](src/Security) | Checks a URL typed by a stranger before the server opens it (SSRF protection). |

## Running the tests

PHP 8.2 or newer with the `dom`, `openssl` and `pdo_sqlite` extensions.

```
composer install
composer test
```

The inventory code uses Laravel. The other two samples have no framework dependencies.

Ariel Tarnowski

All rights reserved. Published for review only.
