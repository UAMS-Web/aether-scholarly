# Citations and the JSON feed

Two template features turn the approved publications of a researcher into formatted citations and a JSON list.

## The `scholarly_citation` modifier

`{{ publication | scholarly_citation:apa }}` formats a publication, an entry or the array a loop gives, as a citation. The parameter is `ama`, `apa` or `vancouver`, and APA is the default. A value that is not a publication, or a style that is none of the three, comes back unchanged, so a page keeps rendering.

For one publication with two authors, the three styles read:

| Style | Citation |
| --- | --- |
| AMA | McCoy LM, Chapel C. Gastric bypass and weight loss. Journal of Metabolic Surgery. 2020;12(3):201-209. doi:10.1000/jms.2020.201 |
| APA | McCoy, L. M., & Chapel, C. (2020). Gastric bypass and weight loss. Journal of Metabolic Surgery, 12(3), 201-209. https://doi.org/10.1000/jms.2020.201 |
| Vancouver | McCoy LM, Chapel C. Gastric bypass and weight loss. Journal of Metabolic Surgery. 2020;12(3):201-9. doi: 10.1000/jms.2020.201 |

- A part the publication lacks is left out; APA prints `(n.d.)` for a missing year.
- Authors are stored given name first, so the last word is the surname and each earlier word gives an initial.
- AMA keeps the first three authors and adds `et al` above six. Vancouver keeps the first six. APA keeps up to 20, then 19, an ellipsis and the last.
- Journal names print as stored, and are never abbreviated.

## The publications field

The researcher fieldset's read-only `scholarly_publications` field summarizes a researcher's approved publications in the Control Panel: a badge with the count, the five most recent with journal and year, and a link to the publications list. It stores nothing, so it adds no data to the entry.

## The `scholarly:feed` tag

`{{ scholarly:feed researcher="ada-lovelace" style="apa" limit="10" sort="publication_date:desc" }}` prints a JSON array of the researcher's approved publications. The researcher is an entry id or slug. Each item has the fields `scholarly:publications` gives (`title`, `journal`, `publication_date`, `authors`, `doi`, `pmid`, `external_urls`) plus `doi_url`, `formatted_authors` and `citation`, the last two in the `style`. An unknown researcher, a researcher with nothing approved and an unknown style print `[]`. The JSON escapes `<`, `>` and `&`, so it is safe inside a script element.
