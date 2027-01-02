# PayPossible Magento 2 Payment Gateway

**PayPossible** is a multi-lender platform that provides financing and leasing options at the point of sale. This extension integrates the PayPossible Payment Gateway into Magento 2, enabling merchants to offer flexible payment options to their customers.

## Features

- Seamless integration with PayPossible's API for financing and leasing options.
- Configurable in Magento's admin panel with options for test mode, merchant ID, and custom API tokens.
- Redirects customers to PayPossible's secure payment page for completing the checkout.
- Handles callback responses to update order status automatically.
- Tells PayPossible when an order ships, is cancelled from the admin order page, or is refunded in full.

## Requirements

- Magento Open Source / Adobe Commerce 2.4.7, 2.4.8 or 2.4.9
- PHP 8.2–8.5, as supported by your Magento version
- PayPossible API credentials (merchant ID, merchant token)

### Supported versions

| Magento | PHP, tested in CI | PHP, also installable | Tested with (CI) | PHPUnit (unit tests) |
|---|---|---|---|---|
| 2.4.9 | 8.4, 8.5 | 8.3 | MariaDB 11.8, OpenSearch 3.10 | 12 |
| 2.4.8 (tested on 2.4.8-p5) | 8.3, 8.4 | 8.2 | MariaDB 11.4, OpenSearch 3.10 | 10 |
| 2.4.7 (tested on 2.4.7-p10) | 8.2, 8.3 | | MariaDB 10.11, OpenSearch 2.19 | 9 |

- **Tested in CI:** every pull request installs the module into that Magento release on that PHP version and runs the unit tests (see [Continuous Integration](#continuous-integration)).
- **Also installable:** Composer allows the combination, but CI doesn't run it.
- **2.4.6 and earlier can't be installed.** The module requires `magento/framework` ^103.0.7, which is 2.4.7 or later.
- For the PHP, database and search versions each Magento release supports, see Adobe's [system requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements).

### Checkout

The PayPossible payment step works in Magento's standard checkout: Luma, Blank and themes built on them. Hyvä Checkout isn't supported, and neither are headless storefronts (PWA Studio, or custom frontends using GraphQL or REST), because the module has no Hyvä compatibility module and no GraphQL support.

## Installation

### 1. Install via Composer

Navigate to the root of your Magento 2 installation and run the following command to install the PayPossible Payment Gateway module:

```bash
composer require paypossible/payment-gateway
```

### 2. Enable the Module

After the module is installed, enable it with Magento CLI:

```bash
php bin/magento module:enable PayPossible_PaymentGateway
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:flush
```

## Configuration

1. Navigate to the Magento admin panel.
2. Go to Stores > Configuration > Sales > Payment Methods.
3. Under the PayPossible Payment section, configure the following options:
    - **Merchant ID:** Your PayPossible merchant code, the one in your merchant URL (`.../api/v1/merchants/<code>/`).
    - **Merchant Token:** Your PayPossible API token for authenticating requests.
    - **Merchant Name, Address, City, State, Postal Code, Email Address and Phone Number:** Your business details. They're required, and they're sent to PayPossible when an order ships, is cancelled or is refunded. The module ships no defaults for them.
    - **Test Mode:** Yes by default, which sends customers to PayPossible's staging environment. Set it to No to go live.
    - **Payment Method Description:** Description of the payment method displayed to customers.

PayPossible is only offered in the storefront checkout, because the customer applies with PayPossible there. It isn't offered when an admin creates an order.

The settings can differ per website, for example one PayPossible merchant per website. Shipping, cancelling and refunding an order, and `paypossible:audit-orders`, use the settings of the website the order was placed on.

## Usage

1.  Customers will see the PayPossible payment option during checkout.
2.  When selected, the cart and customer data will be sent to PayPossible's API.
3.  Customers will be redirected to PayPossible to complete the financing or leasing process.
4.  Upon completion, PayPossible will redirect the customer back to your Magento store and update the order status.

## Handling Callbacks

PayPossible sends status updates to `paypossible/payment/success`. These callbacks aren't signed, so
the module uses one only as a prompt: it fetches the order the callback names from the PayPossible
API, using the merchant token. It places the Magento order only when PayPossible reports that order
as `approved`, for this merchant, for the lead created for the cart, and for the cart's current total.
Lead and loan updates, and repeated deliveries of the same order, are acknowledged and ignored. Every
decision is logged to `var/log/paypossible.log`.

PayPossible doesn't retry a callback, so if the order lookup fails the module recovers the order itself. It
asks PayPossible for the lead's loans (`GET /api/v1/leads/:id/`), then each loan's orders
(`GET /api/v1/loans/:id/`), and puts each order through the same checks as a callback:

- **When the shopper returns** from PayPossible (`paypossible/payment/redirect`). If an order has been
  placed for their cart, they see Magento's order success page. If not, they see the cart with a notice
  that their application is still being processed.
- **Every 15 minutes, from cron** (`paypossible_recover_orders`), for active carts whose application
  started in the last 7 days. This needs the store's cron to be running (`bin/magento cron:run`).

## Shipments

PayPossible is told about a shipment once, for the whole order. So the module waits for the shipment
that ships the last item of a PayPossible order: it asks PayPossible whether the order can ship,
tells PayPossible it shipped, and then invoices the order. Earlier, partial shipments are saved as
usual with an order comment, and aren't sent to PayPossible. If PayPossible doesn't accept the
shipment, the admin sees why and the order isn't invoiced.

## Refunds

PayPossible refunds an order once, in full. When a credit memo for a PayPossible order is saved, the
module asks PayPossible to refund the whole order. To keep the two systems in step, a credit memo on
a PayPossible order is refused before it's saved unless:

- it is the order's first refund;
- it refunds everything paid: every item, all shipping and no adjustment fee;
- PayPossible reports the order as refundable.

The admin sees the reason. Refund part of an order with PayPossible directly. If PayPossible can't
be reached, the credit memo is refused; try again later. If PayPossible has no record of the order,
the credit memo is saved with a warning.

## Auditing Orders

`bin/magento paypossible:audit-orders` checks every order that has a PayPossible order id against the
PayPossible API. It lists orders whose PayPossible order is unknown, never approved, cancelled, for
another merchant, for a different lead or amount, or shared with another order. It exits with status
1 when it flags anything, and it changes nothing.

## Development

### Code Standards

This project follows Magento 2's coding standards, which are based on PSR-1 and PSR-2. Use phpcs  to check your code before committing changes:

```bash
vendor/bin/phpcs
```

You can fix coding issues automatically by running:

```bash
vendor/bin/phpcbf
```

PHPStan checks types at level 6, with [bitexpert/phpstan-magento](https://github.com/bitExpert/phpstan-magento) for Magento's magic methods and generated classes (`phpstan.neon.dist`):

```bash
vendor/bin/phpstan analyse
```

- **The baseline:** findings that existed in the tests when PHPStan was added are listed in `phpstan-baseline.neon`, and don't fail the run. Production code has none. One test file is excluded from analysis instead; `phpstan.neon.dist` says why. A baseline entry that no longer matches does fail it, so after fixing one, regenerate the file with `vendor/bin/phpstan analyse --generate-baseline phpstan-baseline.neon`. Only regenerate it to remove entries, never to hide a new finding.
- **Pinned versions:** `phpstan/phpstan` and `bitexpert/phpstan-magento` are pinned to exact versions in `composer.json`. Otherwise any `composer update`, such as the PHP 8.5 one below or a lock refresh, could pull in a PHPStan release that changes the findings. Bump them in their own PR, with the baseline regenerated.

### Packaging

Stores install the module from `git archive` of a release tag, which is what Packagist and GitHub serve. `.gitattributes` marks tests, `dev/`, CI and tool configs, and `composer.lock` as `export-ignore`, so they aren't installed. `dev/check-package.sh` checks the archive's top-level contents against an allowlist (commit first; it reads `HEAD`). When you add a top-level file or directory, either add it to that allowlist, if stores need it, or mark it `export-ignore`.

### Testing

Run the unit tests with PHPUnit:

```bash
composer install
vendor/bin/phpunit
```

`composer.json` and the committed `composer.lock` resolve Magento's packages from the public [Mage-OS mirror](https://mirror.mage-os.org/), so no Magento Marketplace keys are needed. The lock is resolved for PHP 8.2 (`config.platform`) against Magento 2.4.8 libraries, so it installs on PHP 8.2–8.4. On PHP 8.5, run `composer update` instead of `composer install`, which resolves Magento 2.4.9 libraries. Don't commit that lock.

To run the tests against a specific Magento release, with the PHPUnit that release uses, run:

```bash
dev/run-unit-tests.sh 2.4.7-p10 php8.3   # PHPUnit 9
dev/run-unit-tests.sh 2.4.8-p5 php8.4    # PHPUnit 10
dev/run-unit-tests.sh 2.4.9 php8.4       # PHPUnit 12
```

The script builds a scratch project from the public Mage-OS mirror, so no Magento Marketplace keys are needed. It installs a copy of the working tree, including uncommitted changes, the way a store would. Set `WORK_DIR` to choose where the project is built.

On PHPUnit 12 (2.4.9) the script fails the run if any test creates a mock without configuring an expectation. Use `createStub()` for collaborators a test only reads from, `createMock()` only where it sets expectations, and the helpers in `Test/Unit/TestDoubleTrait.php` for partial doubles (`partialStub()`) and for building classes with stubbed dependencies (`newObject()`).

### Continuous Integration

GitHub Actions runs these checks on every pull request and on every push to `main`:

- **`static`** (`.github/workflows/static.yml`): `php -l` on PHP 8.2–8.5, then `composer validate --strict`, `dev/check-package.sh`, `phpcs`, PHPStan, `dev/check-dependencies.sh` and `shellcheck`. It installs from `composer.lock`, from the Mage-OS mirror, so it needs no Marketplace keys.
- **`unit`** (`.github/workflows/unit.yml`): `dev/run-unit-tests.sh` on each Magento and PHP version in the [Supported versions](#supported-versions) table's "tested in CI" column.
- **`install`** (`.github/workflows/install.yml`): `dev/run-install-test.sh` on the same Magento and PHP versions, with MariaDB and OpenSearch service containers. It installs the module into a real Magento project and runs:
  - `setup:install`, `setup:upgrade` and `setup:db:status`;
  - a check that `etc/db_schema_whitelist.json` matches `db_schema.xml`;
  - `setup:di:compile` and `setup:static-content:deploy`;
  - `paypossible:audit-orders --help`.

To run the install test locally, start a database and OpenSearch, for example:

```bash
docker run -d --name magento-db -p 3306:3306 -e MARIADB_ROOT_PASSWORD=magento -e MARIADB_DATABASE=magento mariadb:11.8
docker run -d --name magento-search -p 9200:9200 -e discovery.type=single-node -e DISABLE_SECURITY_PLUGIN=true \
    -e DISABLE_INSTALL_DEMO_CONFIG=true opensearchproject/opensearch:3.10.1
DB_PASSWORD=magento dev/run-install-test.sh 2.4.9 php8.4
```

The script empties the database it's given.

When a new Magento patch release comes out, update the versions in `unit.yml`, `install.yml`, the [Supported versions](#supported-versions) table and the commands above.

Every job is a required status check on `main`, identified by its exact name, for example `unit (Magento 2.4.7-p10, PHP 8.2)`. The names include the Magento and PHP versions. So when a PR changes the matrix, or renames or adds a job, the old names never report again and the PR can't merge. Once the PR's new checks have run, replace the required checks with the names from its latest commit (`main`'s other protection settings are kept):

```bash
repo=paypossible/magento2-gateway-paypossible
sha=$(gh pr view <number> --json headRefOid --jq .headRefOid)
gh api "repos/$repo/commits/$sha/check-runs" --paginate --jq '.check_runs[].name' | sort -u \
  | jq -R '{context: ., app_id: 15368}' | jq -s '{strict: false, checks: .}' \
  | gh api -X PATCH "repos/$repo/branches/main/protection/required_status_checks" --input -
```

`15368` is the GitHub Actions app, so only Actions can satisfy these checks. Changing branch protection needs admin access to the repository.

To test the integration, enable Test Mode in the configuration and use the PayPossible staging environment.

## Uninstall

To remove the module from your Magento 2 installation, run the following commands:

1. Disable the module:
    ```bash
    php bin/magento module:disable PayPossible_PaymentGateway
    ```
2. Remove the module via Composer:
    ```bash
    composer remove paypossible/payment-gateway
    ```
3. Run Magento upgrade and cache flush:
    ```bash
    php bin/magento setup:upgrade
    php bin/magento cache:flush
    ```

## Contributing

If you find a bug or would like to contribute to this project, please open an issue or submit a pull request on the project's repository.
