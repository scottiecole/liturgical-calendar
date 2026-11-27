# Catholic Liturgical Calendar (US)

A WordPress plugin that shows the liturgical calendar for the Dioceses of the United States: today's celebration, a monthly calendar colored by liturgical season, upcoming Holy Days of Obligation, and links to each day's Mass readings from the USCCB.

Built for [The Catholic Community](https://thecatholiccommunity.com/liturgical-calendar/).

![The liturgical calendar page](.github/assets/screenshot.png)

## Features

- **Today card:** the day's feast or saint, its rank (Memorial, Feast, Solemnity), liturgical color, season, and Sunday/weekday cycle, with a button to that day's readings.
- **Month calendar:** each day carries its liturgical color. Solemnities and feasts are bold, and optional memorials are in italics. Click any day to open its readings on [bible.usccb.org](https://bible.usccb.org/). On phones the grid becomes a list.
- **Fasting and abstinence:** Ash Wednesday and Good Friday are marked for fast and abstinence, and the Fridays of Lent for abstinence, except when a solemnity falls on a Friday (canon 1251).
- **Upcoming Holy Days of Obligation:** the next three, following the US norms. Jan 1, Aug 15, and Nov 1 are not obligatory when they fall on a Saturday or Monday, and the obligation does not move with a transferred Immaculate Conception.
- **Season note:** a short explanation of the current season, and a note when the next season begins within three weeks.

## Installation

1. Download `liturgical-calendar.zip` from the [latest release](../../releases/latest). Don't use GitHub's "Source code" zip, which unpacks into a differently named folder.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip, and activate it.
3. Activating creates a draft page called **Liturgical Calendar** with the calendar already on it. Review it and publish.

Requires WordPress 5.8+ and PHP 7.4+.

## Shortcodes

| Shortcode | Shows |
| --- | --- |
| `[liturgical_calendar]` | Everything: today card, month calendar, season note, and holy days |
| `[litcal_today]` | The today card only, good for a homepage or sidebar |
| `[litcal_month]` | The month calendar only |
| `[litcal_info]` | The season note and upcoming holy days only |

## How it works

- Calendar data comes from the [Liturgical Calendar API](https://litcal.johnromanodorazio.com/), the US national calendar, requested one civil year at a time.
- Your server fetches each year once, caches it for a week, and keeps a permanent backup copy. If the API is down, the page keeps working from the last good copy. After a failed request, it waits 15 minutes before trying again.
- Everything is rendered on your server. No third-party scripts load in the visitor's browser, and all API data is escaped before output.
- Visitors can browse from last year through two years ahead. Requests outside that range are ignored.
- Deactivating the plugin clears its cached data and leaves your page alone.

### Timezone

"Today" follows the timezone in **Settings → General**. Pick a city (for example, Chicago) rather than UTC or a fixed offset, so the calendar changes days at your local midnight and handles daylight saving time.

### Page caching

If your host caches pages (for example, GoDaddy Managed WordPress), a cached copy can keep showing yesterday as "today" after midnight. Exclude the calendar page from the page cache, or flush the cache daily.

## Customizing

Change the season notes with the `litcal_us_season_blurbs` filter. Keys are `ADVENT`, `CHRISTMAS`, `LENT`, `EASTER_TRIDUUM`, `EASTER`, and `ORDINARY_TIME`.

```php
add_filter( 'litcal_us_season_blurbs', function ( $blurbs ) {
	$blurbs['ADVENT'] = 'Your own description of Advent.';
	return $blurbs;
} );
```

To use a self-hosted copy of the API, filter `litcal_us_api_base`:

```php
add_filter( 'litcal_us_api_base', fn() => 'https://litcal.example.org/api/v5' );
```

## Credits

- Calendar data: the [Liturgical Calendar Project](https://github.com/Liturgical-Calendar/LiturgicalCalendarAPI) by Rev. John R. D'Orazio (Apache-2.0). It is not an official product of the USCCB or the Holy See.
- Daily readings: links to the [USCCB](https://bible.usccb.org/). No USCCB content is copied or included.

## License

[GPL-2.0-or-later](LICENSE)
