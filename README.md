# Aether Scholarly

A Statamic add-on that aggregates research publications from external sources, scores each candidate against a researcher's profile, and routes the verified ones to the right profile for display on the site. It is the successor to the Scholarly proposal in `UAMS-Web/aether-scholarly#1`; the first build is the ORCID and PubMed path, and the later layers are tracked in `UAMS-Web/aether-scholarly#2`.

## Requirements

- PHP 8.4 or later
- Statamic 6.43.2 or later

## Installation

```bash
composer require uams-web/aether-scholarly
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. To change the add-on's settings, publish its configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-scholarly-config
```

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
