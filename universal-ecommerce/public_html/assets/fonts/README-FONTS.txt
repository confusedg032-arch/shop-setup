Self-hosted fonts for the shop theme. No request is ever made to Google or any other site.

Each file is a Latin-only subset (letters, digits, common punctuation, Latin-1 accents) of the
upstream variable font, limited to weights 400 to 700, saved as woff2. Italic and other scripts were left out.
Each family has its licence next to it (SIL Open Font License 1.1, OFL-<family>.txt).

File                           Family          Upstream version     Notes
dm-sans-latin-var.woff2        DM Sans         4.004                optical size fixed at 14
open-sans-latin-var.woff2      Open Sans       3.003                width fixed at 100
montserrat-latin-var.woff2     Montserrat      9.000
source-sans-3-latin-var.woff2  Source Sans 3   3.052                internal name changed (see below)
lora-latin-var.woff2           Lora            3.008                internal name changed (see below)
bitter-latin-var.woff2         Bitter          3.021                internal name changed (see below)

Reserved Font Names: the licences of Lora, Bitter (Bitter Pro) and Source Sans reserve the font name.
Because these files are modified (subset), their internal font names were changed to neutral names
(Shop Serif One, Shop Serif Two, Shop Sans One). The CSS in theme.css still shows the usual family
names in the admin; only the font file's own name table differs.

To change this set: edit private/app/config/appearance.php (the list) and put the matching woff2 file here.
