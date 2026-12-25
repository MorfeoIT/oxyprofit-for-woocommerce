# wordpress.org store assets

Nothing here is shipped inside the plugin: these are the images the plugin directory
shows on its own pages, read from the `/assets` directory of the plugin's SVN
repository rather than from an installation.

The directory is named `.wordpress-org` and not `assets` because `assets/` in this
repository holds files the plugin actually loads at runtime — the admin stylesheet.
Both end up in SVN, at different paths; sharing one name here would mean shipping the
banners to every store or leaving the stylesheet out of every installation. The second
is what happened, once, and the integration checks caught it.

## What belongs here

| File | Size | Used by | Status |
|---|---|---|---|
| `icon-source.png` | 1254 × 1254 | master for every derived size | present |
| `icon-256x256.png` | 256 × 256 | plugin card, high-density screens | present |
| `icon-128x128.png` | 128 × 128 | plugin card on wordpress.org | present |
| `banner-772x250.png` | 772 × 250 | plugin page header | present |
| `banner-1544x500.png` | 1544 × 500 | plugin page header, high-density | present |
| `screenshot-1.png` … `screenshot-5.png` | any, kept consistent | plugin page gallery | present |

## The icons

A rounded-square app icon on a near-black blue, with a broken circular arrow in a
blue-to-cyan gradient around a calculator, a rising bar chart, a percentage badge
and a stack of coins.

The artwork arrived with an opaque near-white background behind the rounded square,
which would have shown as a white box anywhere the icon sits on something other than
white. The files here have a transparent background with a faded edge; regenerate
them with `scripts/make-icons.ps1`.

Sampled palette: background `#022165` → `#02103E`, primary blue `#0077FD`, cyan
`#13D2FD`, light blue `#9BCEFC`, ice `#E3EFFE`.

The banners are not generated: a banner is a composition, not a resize.
