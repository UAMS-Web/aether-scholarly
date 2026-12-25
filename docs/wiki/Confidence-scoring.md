How the add-on decides whether a fetched publication belongs to a researcher, and what a verifier sees.

## Two tiers

- **A hard identifier is certain.** A work that `scholarly:fetch-orcid` reads from a researcher's ORCID record is matched by the ORCID iD, so it skips scoring and is stored with a confidence score of 1. Works from `scholarly:fetch-scopus` (Scopus Author ID) and `scholarly:fetch-wos` (Web of Science ResearcherID) are matched the same way. Each of those two sources needs an API key (`SCOPUS_API_KEY`, `WOS_API_KEY`) and an institutional subscription, and is skipped with one log line while its key is empty.
- **A name search is scored.** A work that `scholarly:fetch-pubmed` finds by author string could belong to a namesake, so it is scored against what the researcher's confirmed works have in common.

## What the score compares

Each signal is a value from 0 to 1 against the researcher's confirmed works (the publications with the status `approved`):

| Signal | What it measures |
| --- | --- |
| Co-authors | How many of the candidate's other authors also appear on confirmed works (three or more is a full match) |
| Affiliation | Whether the researcher's byline affiliation matches one on a confirmed work |
| MeSH terms | How many of the candidate's MeSH terms appear on confirmed works (three or more is a full match) |
| Journal | Whether a confirmed work is in the same journal |
| Years | Whether the year is inside the researcher's publishing years, falling to 0 ten years outside them |
| Source agreement | Whether more than one source reports the work |

The weights start from a prior (co-authors 0.35, affiliation 0.20, MeSH 0.20, journal 0.10, years 0.05, agreement 0.10). Once a researcher has at least two confirmed works and one rejected work, each signal's weight is how much higher confirmed works score on it than rejected ones, so a signal that does not separate the researcher from namesakes counts for nothing. With enough history (ten labeled works, of both kinds) the weighted score is calibrated, so 0.90 means about 90% of candidates scoring there were confirmed.

A rare surname matching counts for more than a common one: the score is lowered by up to 30% as the surname becomes more common, and a surname at or above a commonness of 0.75 never auto-approves.

A researcher with no confirmed works has nothing to compare with, so every candidate waits in the review queue without a score.

## Notifying verifiers

New candidates reach the verifier by email, a webhook and a Control Panel dashboard widget, each switched on or off in `notifications` in the configuration. With `digest` on, `scholarly:notify` sends one email and one webhook call per verifier for everything new, and the host schedules it daily. Each candidate is announced once. See the README for the settings.

The dashboard widget is added in the host's `config/statamic/cp.php`, as the entry `['type' => 'pending_reviews', 'width' => 50]` in the `widgets` array: the Statamic 6 dashboard has no control for adding one. It lists up to ten candidates the signed-in user may decide on, with a link to the publications listing, and shows nothing when the `cp` channel is off.

## Imported files

`scholarly:import` creates candidates from a BibTeX or CSV export. They skip scoring and are never approved automatically, so a namesake's papers in a researcher's export still meet a verifier. A work is merged into a stored publication by DOI, then PubMed id, then a similar title.

The `Import publications` page in the Control Panel takes the same files from a browser: choose the researcher, upload a `.bib` or `.csv` file (up to 5 MB) and read the counts and the unreadable entries on the page. It runs the same importer as the command and needs the permission to edit publication entries.

## Three bands

| Band | When | What happens |
| --- | --- | --- |
| Auto-approve | The score is at or above the researcher's `scholarly_auto_approve_threshold` and the surname is not common | The publication is stored as `approved` with the time and no verifier |
| Review | Between the floor and the threshold, or the researcher has no threshold | The publication is stored as a `candidate` with its score |
| Discard | Below `discard_floor` | The work is not stored |

## The review page

Candidates in the queue band are decided on the `Review publications` page of the Control Panel. It lists the candidates of the researchers who name the signed-in user as `scholarly_verifier` (a super user sees every candidate), with the title, journal, date, authors, score and links, and records `Approve` or `Reject` for one row or a selection. The user needs only the `access cp` permission, not the right to view the publications collection. A decision the user may not make is refused with a message and changes nothing, even for the other publications in the same selection.

## The score breakdown

Each scored publication stores `confidence_breakdown`: its band, whether a hard identifier matched, and one row per signal with its label, match value from 0 to 1, weight, contribution and a one-line reason. The contributions add up to the raw score, which calibration then turns into the stored `confidence_score`. The Control Panel shows the rows in the `Why this score` field, strongest first, and says so instead when a hard identifier matched. A candidate with no score has no breakdown.

## Feedback

- **A rejected publication stays rejected.** A later fetch of the same work adds its source and researcher to the stored publication and leaves the status alone.
- **A confirmed publication enriches the next run.** Its co-authors, terms, journal, affiliation and year join the researcher's fingerprint the next time the researcher is fetched.
- **A second source raises a queued candidate's score** when it reports the same work, and the candidate is approved if the new score reaches the threshold.

## Settings

| Setting | Where | Values | Default | Effect |
| --- | --- | --- | --- | --- |
| `scholarly_auto_approve_threshold` | Researcher entry | 0 to 1, or empty | empty | The score at or above which a publication is approved without review. Empty reviews every publication. |
| `discard_floor` | `config/aether-scholarly.php` | 0 to 1 | `0.1` | The score below which a name-search candidate is dropped. |
| `surname_prevalence` | `config/aether-scholarly.php` | A map of lowercased surname to people per million | empty | How common a surname is. An unlisted surname counts as rare. |
