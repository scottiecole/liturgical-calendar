# Changelog

## 1.3.1

- The "[ USA ]" tag is now removed from names (for example, Thanksgiving), not just "[ US ]".
- Rank labels in the grid use normal capitalization so long ones like "Commemoration" fit instead of being cut off.
- README: set the WordPress timezone so "today" changes at your local midnight.

## 1.3.0

- Moved the season note and upcoming holy days below the month calendar.
- Panels size to their own content instead of matching heights.
- Shorter names in the grid and holy-day list, for example "All Souls' Day" and "Good Friday". The today card still shows the full name.
- Rank labels no longer break mid-word, and the calendar is marked as English for correct hyphenation.

## 1.2.0

- Added a "tap or click any day" hint and a book icon on each day.
- Added fast and abstinence markers for Ash Wednesday, Good Friday, and the Fridays of Lent, following canon 1251.
- Added an upcoming Holy Days of Obligation panel that applies the US rules for days falling on a Saturday or Monday.
- Added a short note for each season and an announcement when the next season is near.
- Added the `[litcal_info]` shortcode and the `litcal_us_season_blurbs` filter.

## 1.1.0

- Redesigned and centered the layout, with a today card and a refined month grid.
- Plain weekdays are hidden in the grid, since the color bar already shows the season.
- Sundays and All Souls are labeled correctly, and the "[ US ]" tag is removed from names.
- The whole day is clickable, a "Back to today" link appears, and a color legend was added.

## 1.0.0

- First release: a today card, a month calendar, USCCB readings links, caching with a fallback copy, and a draft page created on activation.
