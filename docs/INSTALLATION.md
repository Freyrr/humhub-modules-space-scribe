# Installation

## Requirements

- HumHub 1.19 or later.
- PHP 8.2 or later (the minimum of HumHub 1.19), with the extensions HumHub
  requires itself (GD, Intl, Mbstring, Zip).
- For the export of several spaces, the cron jobs and the queue worker of
  HumHub must run. The export of one space needs neither.

## Installing

1. Copy the module to `protected/modules/space-scribe` (or install it from
   the Marketplace) and enable it in *Administration → Modules*.
2. That is all: the menu of every space, new ones included, has *Export
   conversation* right below *Stream*, for the owner and the administrators
   of the space. Other choices are in *Administration → Modules → Space
   Scribe → Set as default*, for spaces:

   | Default state | Effect |
   | --- | --- |
   | Enabled | The state after the installation. The administrators of a space can deactivate the module in the settings of the space, under *Modules*. |
   | Always activated | As before, but no space can deactivate it. |
   | Deactivated | Only the spaces that activate it have it. |
   | Not available | No space has it. *Export spaces* still works for the system administrators. |

   A space that activated or deactivated the module itself keeps its choice.
3. Look at the settings with *Configure*. The defaults work as they are.

The module creates no tables: there is nothing to migrate, and the collation
of your database does not matter to it.

## Settings of the server

Optional, in `protected/config/common.php`:

```php
'modules' => [
    'space-scribe' => [
        // Seconds a single export may take.
        'maxSeconds' => 900,
        // The same for an export of several spaces. HumHub ends the jobs of
        // its queue after an hour.
        'bulkMaxSeconds' => 3300,
        // Days an export of several spaces is kept.
        'bulkDays' => 7,
        // Where: see below.
        'bulkDirectory' => '@runtime/space-scribe-bulk',
        // Images in PDF and Word are reduced to this width or height...
        'maxImagePixels' => 1200,
        // ...and larger files, in bytes, are only listed.
        'maxImageBytes' => 26214400,
        // Memory, in bytes, that one image may take while it is reduced.
        'maxImageMemory' => 314572800,
    ],
],
```

- **Time limits of the web server.** PHP may work up to `maxSeconds`, but a
  proxy in front of it can give up earlier (often after 60 seconds). If large
  exports end with "504 Gateway Timeout", raise its limit, lower *Most
  content in one export*, or use *Export spaces*, which has no such limit.
- **More than one server.** The queue writes the export of several spaces
  and the web server sends it: `bulkDirectory` must be a folder both of them
  see, and that no browser can reach. Best is one of its own; in a shared one
  the module touches only the folders it made.
- **Base URL.** The queue has no request to learn the address of the platform
  from. The links to the content in an export of several spaces begin with the
  *Base URL* of *Administration → Settings → General*: it must be the address
  the users open, above all where the queue runs in a container or on a server
  of its own. *Export spaces* warns when it is missing or a local address.
- **Processes of PHP.** An export of a single space keeps one busy until it
  ends. *Most exports at the same time* (2) should stay well below the number
  the web server has (`pm.max_children` of PHP-FPM): the search before a PDF
  export has as many places again. Exports of several
  spaces run in the queue, one for each of its workers.
- **Memory.** 128 MB, the default of PHP, are enough: content and comments
  are read some at a time, whatever their number, depth and length. Images are
  reduced one at a time. ImageMagick takes memory for that outside the limit
  of PHP: `maxImageMemory` (300 MB) is the most for one image, enough for a
  photo of 50 megapixels or another image of 19. Larger ones are listed
  instead of shown. Of an animated image one picture is shown,
  and only one at a time is read. An export
  that would need more than PHP allows ends with a message.

## Updating

Copy the new version over the old one, or update it from the Marketplace.

## Disabling

Disabling the module removes its settings, the permissions given in the
spaces and the exports still on the server. The content of HumHub is never
changed by this module.
