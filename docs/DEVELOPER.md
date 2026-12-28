# Developer documentation

- *Running the tests*
- *Development environment and screenshots*
- *Design*
- *What happens when…*
- *Adding a format*

The scripts in `tests/bin` and `tests/docker-compose.yml` are in the [repository](https://github.com/Freyrr/humhub-modules-space-scribe),
not in the package of the Marketplace.

## Running the tests

The tests need Docker. From the module root:

```
bash tests/bin/run-humhub-tests.sh              # unit and functional
bash tests/bin/run-humhub-tests.sh unit --keep  # keep the containers for faster reruns
bash tests/bin/run-humhub-matrix.sh             # HumHub 1.19.0, 1.19.5, 1.19.6 on MariaDB and MySQL
php tests/bin/check-translations.php            # every language translates every text
```

The first script starts the official `humhub/humhub` image, which ships
Codeception and the test suite of HumHub, and a database, installs the test
database and enables the module. The options are explained at its top. With
`--keep`, the documents the tests wrote can be looked at in
`/tmp/space-scribe-samples` of the container.

| Test | What it covers |
| --- | --- |
| `RightToLeftTest` | the search of Arabic and Hebrew before a PDF export |
| `ConversationReaderTest` | which content and comments are exported, for whom, in which order |
| `RichTextParserTest` | the texts of HumHub, as the writers get them |
| `WritersTest`, `FormatsTest` | the files of the six formats, and every setting of the documents |
| `ImageStoreTest` | animations, hostile and damaged images, the real memory of the process, with GD and ImageMagick |
| `FormsTest` | validation, settings, permissions |
| `BulkTest` | the export of several spaces: order, index, access, failures, clean up |
| `RobustnessTest` | failing modules, lost files, lack of time or memory, very long texts, shared folders, random texts |
| `ExportCest` | the pages and downloads through the browser of the test suite, forged requests included |

## Development environment and screenshots

```
bash tests/bin/dev-setup.sh          # HumHub with demo data at http://localhost:8091
bash tests/bin/dev-setup.sh --reset  # start again from nothing
python tests/bin/take-screenshots.py [folder for the exported files]
docker compose -f tests/docker-compose.yml down -v
```

The first script prints the address and the name of the administrator; the
password is at its top. The second one uses the pages as a person would (it
exports one space in every format and three spaces through the queue), so it
is an end-to-end check too. It needs Chrome, `selenium` and `PyMuPDF`.

The demo command can also make a large space and measure an export of it:

```
docker compose -f tests/docker-compose.yml exec -u www-data humhub php /opt/humhub/protected/yii space-scribe-demo/large 5000
docker compose -f tests/docker-compose.yml exec -u www-data humhub php /opt/humhub/protected/yii space-scribe-demo/measure pdf
```

With 5000 posts and their comments, on a laptop with PHP at 128 MB: about 40
seconds in Markdown and Word, 40 to 60 in PDF, never more than 32 MB.

`python tests/bin/build-marketplace-zip.py` builds the package.

## Design

```
ExportForm / BulkForm → ConversationReader → Message → Writer → file
```

- `services/RightToLeft` answers the page, which asks before a PDF export
  (`check` of both controllers), whether to show `views/_rightToLeft.php`;
- `services/ConversationReader` reads the content as the current user, with
  the query HumHub uses for its streams, some at a time, and gives `Message`
  objects: author, dates, blocks of text, attachments, comments. It checks
  each content again with `canView()`.
  Ids are read in pages by date and id, not by offset. A content with more
  than 1000 comments, or 64 KB of them, gives them as a `CommentThread`,
  which the writers walk through while they write: `Message::$comments` is an
  array or that.
- `services/CommentReader` reads those. Both ways give the same tree: at most
  `MAX_DEPTH` levels, and a circle of answers is opened at its oldest
  comment. Nothing calls itself as often as the data is deep.
- `services/ExportSlots` keeps the exports of the web server few, with locks
  of the database (`Yii::$app->mutex`). The searches of `RightToLeft` have
  places of their own: without one the answer is `busy`, and the page asks
  again, so that no process of PHP waits.
- `models/SpaceList` finds the spaces for *Export spaces*. For *Select all* of
  more than `SpaceList::$most` the page sends the texts that were searched
  (`BulkForm::$all`) and the spaces taken out, not thousands of ids.
- `Exporter::hasMemory()` compares the limit of PHP with the memory it has
  *reserved* (`memory_get_usage(true)`), after asking it to give back what is
  free. Use it before anything large.
- `services/RichTextParser` turns the Markdown of HumHub into blocks
  (paragraph, heading, list, quote, table, code, image) with the parser of
  the core, so that no writer has to know Markdown.
- `writers/*` write one message after the other to the disk. The PDF and
  Word writers are part of the module: the usual libraries keep the whole
  document in memory. `PdfDocument` puts only the used characters of the
  fonts in the file.
- `services/ImageStore` reduces the images. `memory_get_usage()` does not see
  what ImageMagick takes, so it estimates that before decoding, and
  `services/Frames` cuts the pictures out of an animation, so that only one at
  a time is decoded.
- `services/DocumentStyle` has the settings of the documents and their
  defaults.
- `Module::enable()` sets the default state of the module in the spaces to
  *Enabled*, unless the administrators chose one: every space has it.
- `services/Exporter` prepares a single export: temporary files, limits,
  names, clean up.
- `services/BulkStore` keeps each export of several spaces in a folder of
  its own, with its state in `state.json`; `jobs/BulkExportJob` has
  `services/BulkExporter` write it as the user who asked for it.

**No tables.** The settings are in the settings of the module, the
permissions in those of HumHub, and the state of an export in the folder of
its result, so that both disappear together. There is no schema or collation
to keep in line with HumHub.

## What happens when…

| Situation | Result |
| --- | --- |
| the module of a content fails, or is not enabled any more | a sentence in place of its text, a line in the log, and the export goes on |
| the access to a content cannot be checked | the content is left out |
| an image is lost, broken, or too large | it is listed as an attachment |
| an image is animated, or a small file with very many pixels | animated: the first picture that is not black is shown, or the first one when all are black or the search takes more than 15 seconds in one export; too many pixels: it is listed as an attachment |
| time, memory or disk are about to end | the export stops before PHP does, with a message; the temporary files are deleted |
| *Export* is clicked again while the file is written | the page sends the form once, until a cookie (`space-scribe-download`, one minute) tells that the download has started. The server allows one export for each user anyway |
| the user closes the page | the export stops or ends; the files are deleted |
| the server dies during an export | its files are deleted by a later export, after a day |
| other users of the server look for the files of an export | each export is written and kept in a folder of its own with the rights 0700, also when the folders around it are open to everybody |
| the queue worker dies during an export of several spaces | the export is shown as interrupted after 30 minutes of silence |
| a space is deleted meanwhile | ZIP: `index.txt` says so. Document: it is left out, or its chapter says so when the index is written already; the page says so |
| comments answer each other in a circle, or very deep | all are written, see `CommentReader` |
| a text is too large for the memory | it is written as it is stored, without its formatting |
| `bulkDirectory` holds files of others | they are never touched |
| the user loses the administration meanwhile, or is disabled | the job writes nothing |
| a request is forged (lists for texts, unknown formats or spaces) | a validation error |
| the menu of the space fails to get the entry | the menu is shown without it |
| the module is disabled | settings, permissions and stored exports are removed |

## Adding a format

1. A constant in `Module`, also in `FORMATS` (and `FORMATS_WITH_IMAGES`).
2. A class that extends `Writer`, or `StructuredWriter` for data, and its
   line in `Exporter::writer()`; the MIME type in the list above it.
3. Its name in `ConfigureForm::formatOptions()`.
4. Tests: `RobustnessTest::testStrangeTexts` and `FormatsTest`.
