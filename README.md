# CBX for Magento 2

CBX is a product configurator. Your customers answer questions about a product, see the price at once and put the
finished configuration into Magento's cart. Checkout, orders, taxes and order e-mails stay Magento's.

- Website and licences: [cbx-configurator.com](https://www.cbx-configurator.com)
- Documentation: [Magento platform guide](https://docs.cbx-configurator.com/docs/platform/magento2/magento2_platform_guide)

## Requirements

| | |
|---|---|
| Magento | 2.4.4 or later, Open Source or Commerce. Tested on 2.4.9 |
| PHP | 8.1 to 8.5, as far as your Magento version allows it. Tested on 8.4 and 8.5 |
| ionCube Loader | 13 or later for PHP 8.1 and 8.2, 14 for PHP 8.3, 15 for PHP 8.4, 15.5 for PHP 8.5 |
| PHP extensions | gd, json, mbstring, mysqli, openssl, soap, xml, zip |

Install the ionCube Loader first, for the website **and** for the command line. `php -v` has to name the
"ionCube PHP Loader".

## Install

Make a backup of the database first. In the root folder of your Magento installation:

```bash
composer require rovexo/cbx-magento:^4.0
bin/magento module:enable Rovexo_Cbx
bin/magento setup:upgrade
```

In production mode, deploy the shop as after every new module. Name the languages of your store views and admins:

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy en_US
bin/magento cache:flush
```

Check the result:

```bash
bin/magento module:status Rovexo_Cbx
bin/magento configbox:migrate --status
```

## Licence key and first product

1. Open **CBX > Dashboard** in the Magento admin. On a new shop a short guide asks for the licence key. You find the key
   in your account on the CBX website. Later you change it on the dashboard under **Licence and add-ons**.
2. Build a product under **CBX > Products**.
3. Open a product in **Catalog > Products**. Under **Customizable Options** add an option of the type
   **CBX Configuration**, choose the CBX product and save.

So that Magento's search finds products by their questions and answers, run once:

```bash
bin/magento configbox:search-index
```

## Update

Make a backup of the database first, and read the notes of the [new release](https://github.com/rovexo/cbx-magento/releases).

```bash
bin/magento maintenance:enable
composer update rovexo/cbx-magento rovexo/cbx-lib
bin/magento setup:upgrade
bin/magento configbox:search-index
bin/magento cache:flush
bin/magento maintenance:disable
```

Keep visitors out with maintenance mode until `setup:upgrade` has run: until then the new files work with the database of the old version. Always name both packages: a new module needs a matching engine.

In production mode, deploy the shop after `setup:upgrade` as after the installation, before `cache:flush` and `maintenance:disable`. If the shop uses Varnish or a CDN, empty its page cache too.

## If setup:upgrade asks for the ionCube Loader

The loader is missing on the command line, or it is too old for your PHP version. Install it and run
`bin/magento setup:upgrade` again. That finishes the installation, nothing has to be removed first.

## Remove

Make a backup of the database first. Then take the **CBX Configuration** option off your products, so that nobody orders
them without a configuration.

```bash
bin/magento module:disable Rovexo_Cbx
composer remove rovexo/cbx-magento
bin/magento setup:upgrade
```

In production mode, deploy the shop afterwards as after the installation. Please use these commands instead of
`bin/magento module:uninstall`.

The tables of CBX stay in the database, so your products are there again if you install CBX later. Their names start with
`configbox_`, `cbcheckout_` and `cbx_`.
