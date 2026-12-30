# ROLLBACK.md — Procedimento de Rollback Seguro

Todos os backups foram criados antes de qualquer alteração em produção (`2026-12-30`).

## 1. Rollback dos Arquivos PHP/CSS/JS/HTACCESS
Backup salvo no servidor em:
`/home1/mar91464/finds.mrhubcompara.com/storage/backups/perf_20261230/`

```bash
cd /home1/mar91464/finds.mrhubcompara.com
cp -a storage/backups/perf_20261230/. .
rm -rf storage/cache/*
```
*(Arquivos novos opcionais que podem ser mantidos ou removidos: `includes/tracking_protection.php`, `includes/cache.php`, `includes/cloudflare_cache.php`, `includes/search_engine.php`, `api/search-suggest.php`, `cron/cleanup_cache.php`, `scripts/backfill_product_url_lookup.php`, `assets/css/style.min.css`.)*

Ou localmente via Git:
```bash
git checkout -- .htaccess index.php includes/db.php includes/catalog_navigation.php includes/affiliate_links.php includes/dhgate_xml_feed.php includes/sitemap_release.php api/affiliate-links.php cron/process_affiliate_links.php templates/header.php templates/home.php templates/deal.php templates/footer.php assets/css/style.css assets/js/main.js
```

## 2. Rollback do Cloudflare Ruleset (`http_request_cache_settings`)
Backup local completo do estado anterior:
`logs/cloudflare_ruleset_backup_20261230.json`

Restauração via API (preserva apenas as 2 regras originais da zona):
```bash
# Substitua <TOKEN> pelo TOKEN_API_CLOUDFLARE do .env (nunca grave o token no Git)
python -c "
import json, urllib.request
bak = json.load(open('logs/cloudflare_ruleset_backup_20261230.json'))
rules = [{'action': r['action'], 'action_parameters': r['action_parameters'], 'description': r.get('description',''), 'enabled': r.get('enabled',True), 'expression': r['expression'], 'ref': r.get('ref')} for r in bak['result']['rules']]
req = urllib.request.Request(
  'https://api.cloudflare.com/client/v4/zones/1fb8c86776d7a483985bb9101dfa765a/rulesets/phases/http_request_cache_settings/entrypoint',
  data=json.dumps({'rules': rules}).encode(),
  method='PUT',
  headers={'Authorization': 'Bearer <TOKEN>', 'Content-Type': 'application/json'}
)
print(urllib.request.urlopen(req).status)
"
```

## 3. Rollback do Banco de Dados (Opcional / Seguro)
Nenhuma alteração destrutiva foi executada em `products`. Se precisar reverter as estruturas auxiliares:
```sql
SOURCE /home1/mar91464/finds.mrhubcompara.com/sql/rollback-perf-avp-optimization-2026-12-30.sql;
SOURCE /home1/mar91464/finds.mrhubcompara.com/sql/rollback-perf-sidecar-url-lookup-2026-12-30.sql;
```

## 4. Rollback do Crontab
Backup salvo no servidor em:
`/home1/mar91464/finds.mrhubcompara.com/logs/crontab_backup_perf_20261230.txt`

```bash
crontab /home1/mar91464/finds.mrhubcompara.com/logs/crontab_backup_perf_20261230.txt
```
