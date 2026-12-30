# Space Scribe

Exports the whole conversation of a space, with its comments, images and list
of attachments, as PDF, Word (DOCX), Markdown, text, JSON or XML.

## Why this module

The stream shows a conversation a few posts at a time. To archive a finished
project, hand it to somebody without an account or read it from the first
post to the last, it has to be a document.

## Features

- **Export conversation**, in the menu behind the gear icon of every space,
  without activating it space by space: choose the format, optionally a
  period, and download the file. It is written in the background, so that a
  large space does not end in a timeout either.
- **Six formats.** PDF and Word to read and print, Markdown and text for
  notes and other tools, JSON and XML for programs, with the images inside
  them as Base64.
- **From the oldest to the newest**, with author, date, link to HumHub,
  formatting, tables, code, images, attachments and the comments with their
  answers.
- **Only what you can see.** The owner and the administrators of a space can
  export it, and allow its moderators and members too. Nobody finds in a file
  more than HumHub shows them.
- **Several spaces at once**, for the system administrators: choose the
  spaces, put them in order, and get one numbered file for each in a ZIP
  file, or one document with an index and the spaces one after the other. It
  is written in the background.
- **The look of the documents** is up to you: paper, orientation, margins,
  size of the text, cover page with your logo, header, footer, page numbers,
  index, description of the space.
- **Light on the server.** Files are written piece by piece: thousands of
  posts need about 30 MB of memory. An export that would take too long or too
  much memory stops with a message, not with an error page.
- **Nothing to install besides the module:** no external program or service,
  and no table in the database.
- English, Italian, German, French, Spanish, Portuguese, Chinese
  (simplified), Russian, Arabic and Japanese.

## Personal data

An export is a copy of what people wrote, outside HumHub: later deletions do
not reach it. Whoever downloads one is responsible for it.

- **The members of a space are not informed about exports**, neither before
  nor after. Where the law or your own rules ask for it, tell them yourself
  that the owner and the administrators can export the conversation.
- The exports stay on the server, outside the folders the browser can reach:
  one of a single space for a day, one of several spaces for 7 days, or until
  its author deletes it. They are deleted together with the account of their
  author. Only the author can download them. Next to them are the id of the
  author and the ids and names of the spaces.
- Nothing is sent to other services, and pictures of other websites are never
  downloaded: they are written as links.

See `INSTALLATION.md` and `MANUAL.md`, and `DEVELOPER.md` for how the module
works and how to run the tests.
