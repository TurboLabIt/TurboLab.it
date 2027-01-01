# [Configurazione server](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/server.md)

- [ ] installare Ubuntu Server (ultima LTS). Installazione `minimized`. Sistema operativo in inglese, layout tastiera Italiano, attivare SSH
- [ ] eseguire [ssh-keys](https://github.com/ZaneCEO/ssh-keys)
- [ ] provisioning del server con [Webstackup](https://github.com/TurboLabIt/webstackup) | la configurazione (`/etc/turbolab.it/webstackup.conf`) da usare [è disponibile qui](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/webstackup.conf) (copia-incollare)
- [ ] **mantenere `INSTALL_GIT_CLONE_WEBAPP=1`** e seguire la procedura
- [ ] [aggiungere la chiave alle Deploy keys](https://github.com/TurboLabIt/TurboLab.it/settings/keys) quando richiesto
- [ ] prendere [link SSH da qui](https://github.com/TurboLabIt/TurboLab.it) quando richiesto per la clonazione
- [ ] clonare in `/var/www/turbolab.it`
- [ ] eseguire il primo deploy: `clear && bash scripts/deploy.sh`


## Modificare la configurazione - config/custom/ ➡ server

I file di configurazione dei server (nginx, PHP, MySQL, cron, logrotate...) stanno in [config/custom/](https://github.com/TurboLabIt/TurboLab.it/tree/main/config/custom): quelli comuni nella cartella principale, quelli di un solo ambiente in `prod/`, `staging/` e `dev/`. Si modificano lì, si committano e arrivano al server con il deploy. 🛑 Mai modificarli direttamente sul server.

In dev li installa invece [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh).

[deploy_run.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/deploy_run.sh) comincia da `zzupdate server`, che aggiorna anche webstackup e gli altri strumenti in `/usr/local/turbolab.it/`. Quelle copie sono di `root` e possono essere indietro: per modificare uno strumento si clona il suo repository da GitHub, si fa push da lì, e i server lo prendono al deploy successivo.

[/info](https://turbolab.it/info) mostra il commit in uso: lo legge da `var/server-info-dump/`, che [server-info-dump.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/server-info-dump.sh) riscrive ogni ora e a ogni deploy, solo in staging e produzione. ⚠️ Il formato lo interpreta `GitCommit::fromDump()`: si cambiano insieme.


## Bloccare un indirizzo IP - zzfirewall

Il firewall dei server è [zzfirewall](https://github.com/TurboLabIt/zzfirewall), configurato da [config/custom/zzfirewall.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/zzfirewall.conf). Gli indirizzi da bloccare stanno in un altro repository, il suo: [lists/blacklist.txt](https://github.com/TurboLabIt/zzfirewall/blob/main/lists/blacklist.txt). Ogni server scarica la lista tutti i giorni alle 12:50, oppure subito con `sudo zzfirewall`.

⚠️ Chi viene bloccato per errore non riesce più ad aprire nessuno dei siti, senza vedere alcun messaggio. Per questo se ne occupa Claude Code, con la skill [.claude/skills/zzfirewall-block-ip](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/zzfirewall-block-ip): `/zzfirewall-block-ip 1.2.3.4` verifica che dietro l'indirizzo non ci siano lettori, utenti del forum o crawler fidati (Googlebot, Bing, Facebook...), poi aggiorna la lista con commit e push.

⚠️ zzfirewall scrive le sue regole con `iptables`, che su Ubuntu finiscono in nftables. Il servizio `nftables.service` va quindi lasciato spento, e `/etc/nftables.conf` non va mai caricato: comincia con `flush ruleset`, che le cancellerebbe tutte. Una regola provvisoria va in una tabella `nft` a parte.
