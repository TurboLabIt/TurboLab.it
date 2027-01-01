# [Infrastruttura per next.turbolab.it](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/next-server.md)

Questo file documenta l'infrastruttura tecnica che eroga l'istanza di test/staging di TurboLab.it (`next.turbolab.it`).

Per le credenziali di accesso e altre informazioni per utenti finali: 🔗 Vedi [docs/next-version-staging.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/next-version-staging.md)


## gateway-1 su turbolab.it

[Il record DNS next.turbolab.it](https://mxtoolbox.com/SuperTool.aspx?action=a%3anext.turbolab.it&run=toolpage) è un CNAME per `turbolab.it`. Ciò nonostante, il server che eroga il sito di produzione è fisicamente separato da quello che eroga `next.turbolab.it`.

Sul server di produzione è attiva la configurazione "[gateway-1](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/nginx.conf)". La preparazione della relativa "webroot" avviene in [scripts/deploy_moment_030.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/deploy_moment_030.sh).

Questo primo gateway DEVE utilizzare certificati HTTPS validi per `next.turbolab.it` (comando di generazione: [https-generate-certs.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/https-generate-certs.sh)).

L'indirizzo IP di `proxy_pass` ivi impiegato DEVE essere quello dell'interfaccia WAN del "tier IV data center" che ospita il server vero e proprio sul quale è in esecuzione `next.turbolab.it`.


## gateway-2 su stargate presso tier IV data center

Presso il "tier IV data center" è presente uno "stargate" che eroga "gateway-2", [nginx-gateway-2-stargate.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/staging/nginx-gateway-2-stargate.conf), al quale si connette il "gateway-1". ⚠️ Tale file di configurazione va scaricato manualmente sullo stargate, così come documentato nel file di configurazione stesso.

La configurazione di "gateway-2" è identica a quella di "gateway-1", con le seguenti eccezioni:

1. i certificati HTTPS sono quelli standard, self-signed, generati da [webstackup](https://github.com/TurboLabIt/webstackup)
2. l'indirizzo IP di `proxy_pass` è quello di LAN del server che eroga next.turbolab.it


## Server finale di staging

Il gateway-2 si connette infine al server che eroga l'istanza di test del sito (`100 (next-tli)`).

Su tale server è attivo l'[autodeploy di Webstackup](https://github.com/TurboLabIt/webstackup/blob/master/script/php-pages/readme.md#how-to-autodeploy) che esegue automaticamente [deploy.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/deploy.sh) a ogni push sul branch `main`.

Il deploy è completo, come in produzione: installa le dipendenze, esegue le migrazioni e ricostruisce gli asset. Con `fast` salterebbe tutti e tre, e staging mostrerebbe il codice nuovo sopra dipendenze e asset vecchi: un build rotto si scoprirebbe solo in produzione.

Un push che arriva durante un deploy aspetta che finisca e viene pubblicato subito dopo (`flock`, in [config/custom/staging/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/staging/cron)). ⚠️ Quando il deploy modifica `scripts/script_begin.sh` si ferma subito dopo il `git pull`, con `The deploy script or script_begin.sh has been updated by the pull! Please run it again!`: riparte al push successivo, oppure a mano.


## Attivazione server finale di staging

- [ ] [Installazione del server (in un container LXC)](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/server.md)
- [ ] [Attivare il catch-all delle email verso catchall-<env>@TLI](https://github.com/TurboLabIt/webstackup/blob/master/config/postfix/redirect-all-template.md)
- [ ] Forzare l'ambiente su "staging": `echo "staging" > /var/www/turbolab.it/env && cat /var/www/turbolab.it/env`
- [ ] Caricare il file privato `.env.staging.local`
- [ ] Caricare il file privato `backup/next-phpbb-config.php` nel percorso `public/forum/config.php`
- [ ] Eseguire l'import dei dati da produzione: `clear && bash scripts/autodeploy-download-import.sh`
