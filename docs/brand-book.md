# Pharmaco

Pharmaco runs the selling, stock and money of a pharmaceutical business on one set of books and closes each day against the cash in the drawer. This is a small first system, made for the landing page: ten colours in one light theme, seven text styles, four spacing steps and three radii. There are no components. The logo is the mark beside the name in Newsreader 600, `ink`: a P for the pharmacy, a cross in its bowl, and the double rule a bookkeeper draws under a closed total. It is a green tile on light backgrounds and a white tile on dark ones (`<x-logo-mark>`, `tone="white"`). The source is `marketing/logo/pharmaco-mark.svg`; `node marketing/logo/icons.mjs` redraws the favicon, the app icons and the shop kits' icons from it.

## The one idea: two columns, one book

The same product serves pharmacies and distributors, so every landing page section is two columns side by side. Pharmacy is always on the left on `pharmacy-tint`, distributor always on the right on `distributor-tint`. Never swap sides and never use one side's colour for the other. Each column opens with a `label` eyebrow that names its audience ("FOR PHARMACIES", "FOR DISTRIBUTORS"), so the colour is never the only cue. What both share (the header, the shared-facts section, the footer) sits on `paper` in `ink`, with no side colour.

## Colour

- `paper` is the page; `surface` is for cards and receipts on top of it. Separate them with a `line` hairline, not a shadow.
- `ink` for text and for the primary button (label in `paper`). `muted` for secondary text.
- `pharmacy` and `distributor` are for labels, links, icons and small solid fills inside their own column. Large areas use the tints.
- `alert` means overdue, short or negative. Nothing else is red.
- **Greys are a cool blue-grey** (the neutral scale, ink and muted text included). To re-tint them, keep each step's lightness and change only its hue, so contrast stays as it is.
- **Strong colours** is the same palette for a dull screen: darker text, visible lines, deeper tints, a step stronger accent. It is a choice of each computer (device chip → Screen).
- **High contrast** is Strong colours and further, for an old screen that shows pale grey as white: the pale greys and accent tints are pulled well down, so an "off" switch, an unselected filter or a grey panel still reads as grey against white cards. Any colour added to `tokens.css` must still read in all three.

## Type

- Newsreader (`display`, `heading`, `subheading`) for headlines: it should read like a printed statement.
- IBM Plex Sans (`body`, `small`) for everything a person reads.
- IBM Plex Mono (`figure`, `label`) for every number from the books and for uppercase eyebrows. Figures are never set in the sans.

All three load from Google Fonts.

## Layout

Columns are separated by `space-2`, padded `space-3` and rounded `radius-lg`. Sections are `space-4` apart. On narrow screens the columns stack, pharmacy first.

## Voice

Plain and exact, in the owner's words: "the drawer", "the books", "what customers owe". State what the system does and what it prevents ("Stock cannot go below zero"). No exclamation marks, no "revolutionary", no emoji. Features that are not built are labelled "Coming soon".

## Iconography

None yet. Until a set is chosen, use no icons; lists are marked with a short `line` rule or a figure in mono.
