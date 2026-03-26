# Perpetual Register

A WordPress plugin to import and display a Perpetual Register from a CSV file. Supports alphabetical browsing with an A–Z navigation interface.

## Features

- Import register data via CSV upload from the WordPress admin
- Two import modes: **Append/Update** (preserve existing data) and **Replace All** (fresh import)
- Alphabetical A–Z navigation on the frontend
- Import history log (last 20 imports)
- Shortcode for easy embedding on any page

## Requirements

- WordPress 5.0+
- PHP 7.4+

## Installation

1. Upload the `perpetual-register` folder to `/wp-content/plugins/`
2. Activate the plugin through the **Plugins** menu in WordPress
3. Go to **Perpetual Register** in the admin sidebar to import your CSV

## CSV Format

Your CSV file must include the following columns (column names are case-insensitive):

| Column | Description |
|---|---|
| `id` | Unique numeric ID for each record |
| `entry` | The name or text to display |
| `lifeStats` | Optional life dates or stats (e.g. `1945–2020`) |
| `sort` | The value used for alphabetical sorting and grouping |

**Example:**

```csv
id,entry,lifeStats,sort
1,John Smith,1940-2020,Smith John
2,Mary Jones,,Jones Mary
```

## Usage

Place the shortcode on any page or post:

```
[perpetual_register]
```

The register will display with an A–Z navigation bar. Clicking a letter filters the list to entries whose `sort` field begins with that letter.

## Import Modes

- **Append / Update** — Adds new records and updates existing ones matched by ID. Existing records not in the CSV are left untouched.
- **Replace All** — Wipes the entire register and imports fresh from the uploaded CSV. A confirmation prompt is shown before proceeding.

## License

GPL-2.0+
