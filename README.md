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

## Scoring

A work found by a name search (`scholarly:fetch-pubmed`) is scored against what the researcher's confirmed works share: co-authors, MeSH terms, journal, affiliation, years and agreement between sources. A work matched by an ORCID iD is certain and skips scoring. The score decides one of three bands: approved without review at or above the researcher's `scholarly_auto_approve_threshold`, queued for a verifier in the middle, and dropped below `discard_floor`. A rejected publication stays rejected when a later fetch finds it again, and a confirmed one enriches the next run. The [confidence scoring page](docs/wiki/Confidence-scoring.md) has the signals, the weights and the settings.

| Setting | Where | Default | Effect |
| --- | --- | --- | --- |
| `scholarly_auto_approve_threshold` | Researcher entry | empty | Score from 0 to 1 at or above which a publication is approved without review. |
| `discard_floor` | `config/aether-scholarly.php` | `0.1` | Score below which a name-search candidate is dropped. |
| `surname_prevalence` | `config/aether-scholarly.php` | empty | People per million by lowercased surname; a common surname lowers the score and never auto-approves. |

## Sources

| Command | Source | Matched by | Needs |
| --- | --- | --- | --- |
| `scholarly:fetch-orcid` | ORCID public API | `orcid_id` | nothing |
| `scholarly:fetch-pubmed` | PubMed E-utilities | `pubmed_author_string` (a name search) | an optional `SCHOLARLY_PUBMED_API_KEY` |
| `scholarly:fetch-scopus` | Scopus Search API | `scopus_author_id` | `SCOPUS_API_KEY` and an institutional subscription |
| `scholarly:fetch-wos` | Web of Science Starter API | `wos_researcher_id` | `WOS_API_KEY` and an institutional subscription |

The Scopus and Web of Science sources switch themselves off while their key is empty: the command writes one log line and one message saying so, fetches nothing and succeeds, so the other sources still run. A work from either is matched by the researcher's identifier, so it is a hard-identifier match and skips scoring, and the identifiers the source reports (`scopus:`, `wos:` and any `orcid:` cross-reference) are stored on the publication as `author_identifiers`. Each fetch reads at most 200 works for Scopus and 200 for Web of Science (four pages of 50).

## Citations and the feed

`{{ publication | scholarly_citation:apa }}` formats a publication as an AMA, APA (the default) or Vancouver citation, and `{{ scholarly:feed researcher="<id or slug>" style="apa" }}` prints a JSON array of a researcher's approved publications with `doi_url`, `formatted_authors` and `citation` added. The [citations page](docs/wiki/Citations-and-feed.md) has the formats and the parameters.

## The review page

`Review publications` in the Control Panel navigation lists the candidates the signed-in user may decide on: those of the researchers who name them as `scholarly_verifier`, or every candidate for a super user. Each row shows the title, journal, date, authors, score and links, with `Approve` and `Reject` on the row and on a selection. A verifier needs the `access cp` permission only: the page does not depend on viewing the `publications` collection. A decision records the verifier and the time, and a refusal (a publication the user may not decide on) is shown and changes nothing, even for the other publications in the same selection.

## The score breakdown

A candidate's `Why this score` field in the Control Panel shows its band (auto-approved, needs review or below the discard floor) and what each signal contributed to the score, with a one-line reason such as "2 known co-authors appear". The signals are co-authors, affiliation, MeSH terms, journal, publication years and source agreement, listed strongest first; the contributions add up to the score before calibration. A work matched by a hard identifier says so and shows no breakdown. The breakdown is stored in `confidence_breakdown` when the work is scored, so a publication stored before the field existed shows none until a fetch scores it again.

## The publications field

The `scholarly::researcher` fieldset includes a read-only `scholarly_publications` field. On a researcher's entry it shows a badge with the number of approved publications, the five most recent (title, journal and year) and a link to the publications list. It stores nothing. Add the fieldset to the researcher blueprint, or add a field of type `scholarly_publications` to it by hand.

## Notifying verifiers

A verifier hears about new candidate publications of the researchers they verify, set in `notifications` in `config/aether-scholarly.php`. Each notice names the researcher, the count pending for the verifier, each candidate's title, journal, year, authors and score, and a link to the review listing.

| Channel | Setting | What it does |
| --- | --- | --- |
| Email | `channels.mail` | Emails the verifier. |
| Webhook | `channels.webhook`, `webhook_url` | Posts the notice as JSON, with a `text` field for Slack and Teams receivers. |
| Control Panel | `channels.cp` | The "Publications awaiting review" dashboard widget lists what the signed-in user may decide on. Statamic 6 reads the dashboard from the host's `config/statamic/cp.php`, so add `['type' => 'pending_reviews', 'width' => 50]` to its `widgets` array. |

A failing channel is logged and does not stop the others. `digest` set to true sends one email and one webhook call per verifier for everything new, from `php artisan scholarly:notify`, which the host schedules once a day. Otherwise the fetch and import commands notify as they store a candidate. A candidate is notified once: `notified_at` records it, so a repeat run does not repeat it.

## Importing a file

`php artisan scholarly:import path/to/export.bib --researcher=<id>` (or `.csv`) imports a BibTeX or CSV export, such as one made from Google Scholar or a reference manager, as candidate publications for one researcher. Imported works are never scored or approved: each waits in the review queue. A work is merged into a stored publication, not added twice, when its DOI, then its PubMed id, then a similar title (90% of the letters and digits) matches. An entry or row that cannot be read is reported with its line and the rest still import. A CSV file needs a header row with a `title` column; `authors`, `year`, `journal`, `doi`, `pmid`, `volume`, `issue` and `pages` are read when present, and a row is one line.

`Import publications` in the Control Panel navigation does the same from a browser: choose a researcher and upload a `.bib` or `.csv` file (up to 5 MB). It calls the same importer as the command, so a file gives the same candidates, merges and unreadable-entry report either way, and the page shows the counts and each problem line. The page is for users who may edit publication entries (`edit publications entries`) and for super users; anyone else is refused and nothing is imported.

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
