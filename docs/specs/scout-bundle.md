<!-- SPDX-License-Identifier: AGPL-3.0-only -->
# Scout ride bundle

The file a Scout **phone** app exports after a ride, and `/scout/review` opens.
A bike computer (Garmin Edge, Hammerhead Karoo) writes a bare `.fit` file; a
phone can also take a photo and a short note at a tag, and a FIT file cannot
carry a photo. The bundle is the FIT file plus those photos and notes, in one
zip, so the review page stays the one place where tags become submissions
(moderation-and-contribution.md, Scout intake).

Decided with the owner on 2026-09-18.

**The Scout app's own specs are held in the Scout repository:**
[docs/SCOUT-BUNDLE.md](https://github.com/cycling-commons/scout/blob/main/docs/SCOUT-BUNDLE.md)
is the app side of this format. This page is what the review page reads;
when the two disagree, fix both in the same change.

A signed-in Scout app can also send tags and photos straight to the
rider's Scout inbox, with no bundle: scout-app-link.md.

## 1. What stays the same

Everything is read in the rider's browser, as with a bare `.fit`. The page
unpacks the zip in memory, reads the ride, and fills the cards. The route is
never uploaded. A card sends the same fields as a card from a bare `.fit`; its photos travel
through the ordinary photo uploader (photo-uploads.md), consent gate included,
**when the rider sends that card**. A photo on a card that is never sent never
leaves the phone.

## 2. Layout

```
scout-2026-09-12-1325.zip
├── ride.fit
├── scout.json
└── photos/
    ├── 20260912T144633Z-1.jpg
    └── 20260912T144633Z-2.jpg
```

Only the files named in `scout.json` are read. Anything else in the zip is
ignored. The zip file's own name is free; the one above is the suggested form.

## 3. `scout.json`

```json
{
  "format": "scout-bundle",
  "version": 1,
  "fit": "ride.fit",
  "tags": [
    {
      "at": "2026-09-12T14:46:33Z",
      "note": "Cobbles start after the bridge",
      "photos": ["photos/20260912T144633Z-1.jpg", "photos/20260912T144633Z-2.jpg"]
    }
  ]
}
```

| Field | Rule |
|---|---|
| `format` | Exactly `"scout-bundle"`. Anything else: the zip is not a bundle, and the page reads it as a plain archive of rides (below). |
| `version` | `1`. Any other version is refused with a message that the bundle is from a newer Scout app and the page should be reloaded. |
| `fit` | Path of the ride inside the zip. |
| `tags[].at` | The **FIT timestamp of the record the tag was written on**, UTC, whole seconds, ISO 8601 with `Z`. This is the link: the page reads the same timestamp from the FIT file for every tag. |
| `tags[].n` | Optional. Only when two tags share one second: `0`, `1`, … in the order they appear in the FIT file. Absent means `0`. |
| `tags[].note` | Optional plain text, one line. It fills the card's name field, which the rider can still edit. Longer than 200 characters is cut at 200. |
| `tags[].photos` | Optional list of paths inside the zip. JPEG or WebP. |

A **surface stretch** is keyed on the tap that **starts** it.

## 4. Photos

- JPEG or WebP, at most 15 MB each (`PhotoProcessor::MAX_BYTES`).
- File names follow `<at in compact form>-<number>.<ext>`, for example
  `20260912T144633Z-1.jpg`. The name is for people; the link is the `photos`
  list, so a name that breaks the pattern still works.
- Photos may keep their EXIF, GPS included. The server strips all of it on
  upload, as for any photo.
- Each photo is uploaded with its tag's place (a stretch: its start point),
  because the upload refuses a photo with no place. The same holds for a
  photo a rider adds by hand on the review page.

## 5. What the page does with a mismatch

- An entry whose `at` (and `n`) matches no tag: counted in the panel's fact
  lines ("notes or photos match no tag"), never guessed onto the nearest tag.
- A photo path that is missing from the zip, too large, or not JPEG/WebP:
  skipped and counted the same way.
- A tag the rider removes from the review takes its photos with it; nothing
  uploads.

## 6. Limits

The page does not open as a bundle a zip whose `scout.json` is over 1 MB, whose
ride is over 64 MB, or whose unpacked total is over 300 MB; it checks the sizes
before inflating anything but `scout.json` (`BUNDLE_LIMITS` in
`scout-bundle.js`), and then reads the zip as a plain archive of rides (§7).
These guard the browser, not the server; the server's own limits still apply
to every photo.

## 7. Where the code is

- Reader: `web/assets/map/scout-bundle.js` (pure: zip bytes in, ride bytes
  plus a note/photo index out; node-tested in `web/tests/js/scout-bundle.test.mjs`).
- Zip: `web/assets/lib/fflate-0.8.3.js` (MIT, vendored verbatim).
- Review page: `web/assets/map/scout-review.js` opens `.fit` or `.zip`, fills the cards, and
  hands a card's photos to the uploader on send. A `.zip` that is not a bundle
  (no `scout.json`, another `format`, or over the bundle limits) is read for its
  `.fit` and `.fit.gz` files (`web/assets/lib/ride-archive.js`): one ride opens
  the review, several go to several-rides mode
  (`docs/specs/traffic-measurements.md` section 3.2), none is refused. Only a
  bundle of a newer `version` is refused.
