# Manual

- *Exporting a space*
- *What the file holds*
- *Who can export*
- *The formats*
- *Exporting several spaces*
- *Settings*
- *Messages and what to do*
- *JSON and XML in detail*

## Exporting a space

Open the space and choose *Export conversation* in the menu behind the gear icon
of its header. Every space has it as soon as the module is installed; you see it when you may
export the space, see *Who can export*. If it is missing, the module was
deactivated in the space (settings of the space, *Modules*) or by the
administrators of the platform, or you do not have the permission.

1. **Format**: one of those the administrators allow.
2. **From** and **To**: empty for the whole conversation. Both days are
   included, in your time zone, and count for the day the content was
   created; its comments come along whatever their date.
3. **Include the comments** and **Include the images**.
4. *Export*. The queue of HumHub writes the file. Stay on the page, and the
   download starts by itself when it is ready; or leave it, and come back for
   the file: it is above the form, for you alone. Some thousands of posts take
   about a minute. Clicking again changes nothing meanwhile.

The file is kept on the server for a day, then it is deleted; *Delete* does it
at once. *Cancel* stops an export that is not finished.

The file has the name of the space with the date and the time to the second,
such as `website-redesign-2026-12-28_22-45-12.pdf`: a later export never has
the name of an earlier one. An export of several spaces is called
`spaces-2026-12-28_22-45-12.zip`. On the server every export has a folder or
file of its own, with a random name, so that two of them never meet.

## What the file holds

At the top: the name of the space, its description, the period, how much
content there is, who exported it, when, and the time zone of the dates.
Then, from the oldest to the newest:

- every **content** of the stream: posts, and those of other modules (polls,
  events, wiki pages, tasks…) with their title and main text. Other parts of
  them, such as the answers of a poll, are not in the text: a link leads to
  them;
- its **author** and **date**, whether it was edited or archived, and a link
  to it;
- its **images**, and the list of its other **attachments** with size and
  link. The attachments themselves are not in the file, videos included. Of
  an animated image PDF and Word show one picture: the first one that is not
  completely black;
- its **comments** and their answers, each below the one it answers. HumHub
  has one level of answers; if its database holds more, those below the
  eighth level follow the one they answer without moving further right.

Left out: drafts, content scheduled for later, deleted content, content whose
author is disabled when HumHub hides it, and everything you cannot see.
Archived content is included.

Links lead to HumHub: who opens them needs an account that may see the
content. Pictures of other websites are written as links.

## Who can export

- The **owner** and the **administrators** of a space. In the permissions of
  the space (*Security → Permissions*) they can also allow *Export the
  conversation* to moderators and members. People who are not members, and
  guests, can never export.
- Everybody exports **what they can see**, nothing else.
- The members of the space are **not informed** when somebody exports it.
- One export at a time for each user. It is not possible while you act as
  another user.
- Content of users you have blocked is included: blocking hides it from your
  stream, but you may still open it, and an export is never cut silently.

## The formats

| Format | Good for | Images | Notes |
| --- | --- | --- | --- |
| PDF | reading, printing, archiving | inside | Emoji the fonts do not have are written with their name, such as `[tada]`. Arabic and Hebrew are not shaped nor turned from right to left: use Word for them, see below. |
| Word (DOCX) | editing, all languages | inside | Word computes the page numbers when it opens the file. |
| Markdown (MD) | notes, wikis | links | The links to images work for who is logged in to HumHub. |
| Text (TXT) | everything | links | No formatting; comments are moved to the right. |
| JSON, XML | programs, archives | inside, as Base64 | See *JSON and XML in detail*. |

### Arabic and Hebrew in PDF

Before a PDF export the page looks for text in Arabic, Hebrew or another
language written from right to left, in the content, the comments, and the
names of the space and of the authors. When there is some, a notice lets you
**export to Word** instead, which shows it correctly, or **continue with
PDF**. Closing the notice goes back to the form. For several spaces it lists
the ones with such text.

The search takes 20 seconds at most: in a very large export it can end
before it finds the text, and the export then starts without the notice. Two
searches run at a time on the whole platform. While others are searching, the
page waits for its turn for about 20 seconds; then, too, the export starts
without the notice.

## Exporting several spaces

For system administrators: *Administration → Modules → Space Scribe →
Configure*, tab *Export spaces*.

1. **Select the spaces.** They go to the top in the order you select them;
   change it by dragging or with the arrows. The list starts with 50 spaces:
   *Show more spaces* adds others, *Find a space* searches all of them.
   *Select all* takes every space that matches the search, also those not
   shown yet. Up to 1000 they are listed, and you can put them in order. Of
   more, a line above the list says what is selected: they follow the spaces
   you selected before, in the order of their names, and you can still take
   single ones out.
2. **Result**:
   - *One file for each space* in a ZIP file: `01-first-space.pdf`,
     `02-second-space.pdf`… and `index.txt`, which lists them with the
     number of items. If a space cannot be exported, the others still are,
     and `index.txt` says so.
   - *One document*: an index, then the spaces one after the other. In PDF
     the index has page numbers and links, and the spaces are bookmarks; in
     Word and Markdown it has links. In JSON and XML the spaces are the
     items of one file.
3. Format, period, comments and images, as for one space.
4. *Export*. The queue of HumHub writes it; the page shows how far it is, and
   you can leave it. Come back to download the result.

Good to know:

- it holds **what you can see**. HumHub lets a system administrator see the
  private content of a space only as its member, or with the right to manage
  all content. The other spaces are marked *public content only*, in the list
  and in the file;
- the module does not have to be enabled in the spaces;
- *Most content in one export* does not count here;
- the result is deleted after 7 days, when you delete it, or together with
  your account. Other
  administrators do not see it;
- one at a time for each administrator. *Cancel* stops it;
- it is not possible while you act as another user.

## Settings

*Administration → Modules → Space Scribe → Configure*. They are the same for
every export, and count from the next one. Margins, size of
the text, page numbers and the texts at the top and at the bottom are in the
section *Advanced*, which a click opens. *Reset to defaults* puts all of them
back to the values below, after a confirmation; stored exports and the
permissions of the spaces stay as they are.

| Setting | Default | |
| --- | --- | --- |
| Available formats | all | |
| Most content in one export | 5000 | Larger spaces are exported one period at a time. 0: no limit. |
| Allow images in the files | yes | No: they are always listed as links. |
| Description of the space below its name | yes | When the space has one. |
| Index of the spaces at the beginning | yes | When a document holds several. |
| **PDF and Word** | | |
| Paper size, orientation | A4, portrait | Or Letter, landscape. |
| Margins | normal | Narrow, normal or wide: 1.3, 2 or 3 cm. Top and bottom are never below 2 cm. |
| Size of the text | normal | Small, normal or large: 9, 10 or 12 points in PDF. |
| Page numbers | page and total | Such as 3 / 12; page only; none. |
| Text at the top, text at the bottom | empty, `{title}` | `{title}` is the name of the space, `{site}` the one of the platform, `{date}` the day of the export. In a Word document with several spaces `{title}` is the title of the document. |
| Cover page | no | The logo of the platform (its name, when it has no logo), the title and the details on a page of their own, without header and footer. |
| Start each space on a new page | yes | When a document holds several. |
| **Markdown and text** | | |
| Line between one content and the next | yes | |
| **JSON and XML** | | |
| Largest image in the file | 5 MB | Larger ones are listed with their link. |

## Messages and what to do

- *This export would hold … items; at most … are allowed.* Choose a shorter
  period, or ask an administrator to raise the limit.
- *This export is too large for the server.* It needs more time, memory or
  disk than there is. Choose a shorter period, or leave out the images.
  `INSTALLATION.md` tells administrators which limits can be changed.
- *Another export of yours is still running.* One runs at a time for each
  user, for instance in another space. Wait until it is finished, or
  cancel it there.
- *This content cannot be read because of an error.* In a file: the module
  this content belongs to failed. The rest of the export is complete.
- *The links to HumHub in these files will not work.* Only system administrators
  see it: the *Base URL* in *Administration → Settings → General* is missing or is a
  local address, such as `http://localhost`. Set the address the users open,
  then export again.
- *Waiting for the background jobs of HumHub*, for more than some minutes:
  the queue worker does not run. See *Administration → Information*.

The reason of an error is in the log of HumHub (*Administration → Information
→ Logging*), category `space-scribe`.

## JSON and XML in detail

Both hold the same data. `formatVersion` changes only when programs that read
the file would have to change too. New fields can appear without that.

```json
{
  "generator": "Space Scribe for HumHub", "formatVersion": 1,
  "exported": "2026-12-28T17:44:38+00:00",
  "exportedBy": "Laura Conti", "exportedById": "03d4e228-…",
  "timeZone": "Europe/Rome", "from": null, "to": null,
  "withComments": true, "language": "en",
  "spaces": [{
    "id": 1, "guid": "8041198a-…", "name": "Website redesign",
    "description": "…", "url": "https://…",
    "publicContentOnly": false, "contentCount": 5,
    "content": [{
      "id": 3, "type": "post",
      "created": "2026-11-28T17:41:25+00:00", "updated": null,
      "visibility": "private", "archived": false,
      "author": {"id": "0bac1952-…", "name": "Marco Rossi"},
      "url": "https://…",
      "text": "First draft of the **home page**",
      "plainText": "First draft of the home page",
      "files": [{
        "id": "00dba85d-…", "name": "home-page.png",
        "mimeType": "image/png", "size": 2948, "url": "https://…",
        "inText": false, "data": "iVBORw0KGgo…"
      }],
      "comments": [{"id": 5, "type": "comment", "…": "…", "comments": []}]
    }]
  }]
}
```

- `spaces` has one item, or several when they are exported as one document.
- `type` is `post`, `comment` or the kind of content (`poll`, `wikipage`…).
  `title` is there when the content has one.
- `text` is the text as HumHub stores it, in Markdown; `plainText` has no
  formatting. When the module of a content gives no text, `text` is `null`.
- `created` and `updated` have their time zone; `updated` is `null` when the
  content was not edited. `timeZone` is the one of `from` and `to`.
- `author.id` is `null` when the user was deleted.
- `inText` tells the images shown inside the text from the attachments.
- `data` holds the image exactly as it was uploaded, in Base64. It is missing
  for other files, for images over the limit of the settings, and when images
  are not included.

In XML each name is an element (`<export>`, `<spaces>`, `<space>`,
`<contents>`, `<content>`, `<files>`, `<file>`, `<comments>`, `<comment>`),
what is `null` in JSON has no element, and `data` has the attribute
`encoding="base64"`.
