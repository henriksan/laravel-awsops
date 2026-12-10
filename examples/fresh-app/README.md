# fresh-app

A new Laravel app (`composer create-project laravel/laravel`) with `henriksan/laravel-awsops`
and Laravel Octane, and the AWS Fargate kit committed exactly as the package's scaffold
command wrote it.

## What it proves

- The kit's files are the current output of the command, byte for byte: CI re-runs the
  scaffold and fails on any diff.
- The scaffolded workflows pass actionlint.
- The scaffolded image builds, and its web role answers `GET /up`.
- The scaffolded Terraform root passes `terraform fmt`, `validate`, tflint and
  `terraform test` (a mocked plan; nothing is applied).

## How it was scaffolded

```bash
php artisan ops:aws:scaffold --force --name=fresh-app --region=eu-west-1
```

`composer.json` sets `config.platform.php` to 8.4.0, so the image is built on PHP 8.4.

## The package and the lock

`composer.json` takes the package from `packages/laravel-awsops`, a path repository. CI fills
that directory from the commit under test (`git archive` of the package paths only) and runs
`composer update`, which writes `composer.lock`. Neither `packages/` nor `composer.lock` is
committed.

## Applying

`terraform apply` is a manual step for the owner and is never run by CI.
