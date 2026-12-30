Changelog
=========

1.0.1 (December 30, 2026)
-------------------------
Changes asked for by the HumHub Marketplace.

- *Export conversation* moved from the menu of the space to the menu behind the gear icon in its header.
- An export of a single space is written in the background too, so that large spaces never end in a timeout: the download starts by itself, or the file waits on the page for a day. The setting *Most exports at the same time* is gone, as the queue of HumHub decides it.
- The exports are deleted together with the user who made them.
- Settings: margins, size of the text, page numbers, header and footer are in the section *Advanced*.
- The notice before a PDF export and the tabs are those of HumHub; the loading icon made by hand is gone.
- The README tells that the members of a space are not informed about exports.
- Wording: "3 items can be exported" instead of "3 content can be exported".

1.0.0 (December 28, 2026)
-------------------------
First version.

- *Export conversation* in the menu of every space, below *Stream*, as soon as the module is installed: PDF, Word (DOCX), Markdown, text, JSON and XML, the whole conversation or a period.
- A permission of the space, by default for its owner and administrators. A file holds only what its author can see.
- A notice before a PDF export with text in Arabic, Hebrew or another language from right to left, which PDF files do not show correctly: take Word instead, or go on.
- *Export spaces* for the system administrators: several spaces in a chosen order, as numbered files in a ZIP file or as one document, written in the background.
- Settings: formats, largest export, exports at the same time, images, paper, orientation, margins, size of the text, page numbers, header and footer, cover page, index, description of the space, lines between the content, largest image in JSON and XML files; a button puts the defaults back.
- No tables in the database.
