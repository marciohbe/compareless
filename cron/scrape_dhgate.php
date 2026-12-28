<?php
/**
 * MrHub Compara — cron/scrape_dhgate.php
 * Scrapes DHgate product listings (via m.dhgate.com) or individual
 * product URLs, builds canonical yfaf affiliate links, applies the
 * 85% discount cap and counterfeit blacklist, generates per-deal SEO,
 * and upserts into the products table.
 *
 * USAGE (CLI):
 *   php cron/scrape_dhgate.php --token=YOUR_TOKEN --dry-run --limit=20
 *   php cron/scrape_dhgate.php --token=YOUR_TOKEN --keywords="wireless earbuds,desk lamp" --limit=50
 *   php cron/scrape_dhgate.php --token=YOUR_TOKEN --url="https://pt.dhgate.com/product/.../1130815811.html" --dry-run
 *
 * USAGE (web):
 *   /cron/scrape_dhgate.php?token=YOUR_TOKEN&dry=1&limit=10
 */
declare(strict_types=1);

$dhgateForceScrape = true;
require __DIR__ . '/sync_dhgate.php';
