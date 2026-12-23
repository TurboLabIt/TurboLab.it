# [next.turbolab.it (istanza di staging)](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/next-version-staging.md)

All'indirizzo [next.turbolab.it](https://next.turbolab.it) è disponibile l'istanza di staging di TurboLab.it. Le credenziali di accesso sono:

- username: `tli_staging`
- password: `staging_tli`


## ⚠️ Istanza "semi-pubblica"

`next.turbolab.it` è un sito "semi-pubblico", nel senso che:

1. **⚠️ non dobbiamo mai linkare le pagine di next.turbolab.it** quando le stesse pagine sono presenti sull'istanza di produzione
2. non dobbiamo mai scrivere direttamente sul sito o sul forum le credenziali di accesso

Piuttosto, vogliamo sempre linkare il presente documento ([permalink](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/next-version-staging.md)).

D'altro canto, è bene capire che il presente documento è disponibile pubblicamente, e contiene tutte le informazioni necessarie per accedere all'istanza di staging. È dunque necessario **trattare l'istanza di staging come un sito pubblico**, mantenendo il massimo decoro e professionalità anche durante le prove.


## Codice sorgente

Al contrario dell'istanza di produzione, next.turbolab.it utilizza SEMPRE il codice più aggiornato disponibile sul [repository GitHub](https://github.com/TurboLabIt/TurboLab.it): a ogni push sul branch `main` si aggiorna da solo ([Server finale di staging](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/next-server.md#server-finale-di-staging)).


## Dati di test

L'istanza di staging utilizza **una copia** dei seguenti dati di produzione:

- database del sito (articoli, tag, ...)
- database del forum (discussioni, commenti agli articoli, utenti registrati, ...)
- file scaricabili, allegati agli articoli
- immagini caricate all'interno degli articoli

È dunque possibile **creare, modificare, eliminare liberamente qualsiasi elemento**, senza che le modifiche si riflettano sul sito di produzione.

Di contro, è bene notare che ogni importazione dei dati di produzione, lanciata a mano con [autodeploy-download-import.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/autodeploy-download-import.sh), **sovrascrive** i dati presenti su next.turbolab.it.


## Invio email

Le email inviate dall'istanza di staging non arrivano a destinazione. Non è dunque possibile effettuare alcuna prova che riguardi l'invio di email.


## 🔗 Vedi anche

- [docs/next-server.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/next-server.md) — infrastruttura e setup del server di staging
