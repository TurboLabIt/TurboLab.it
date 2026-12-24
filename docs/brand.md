# [Logo e icone di TurboLab.it](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/brand.md)

⚡ Questa pagina è raggiungibile anche dall'indirizzo [TurboLab.it/logo](https://turbolab.it/logo)


## Logo TurboLab.it

![Logo TurboLab.it](https://turbolab.it/images/logo/turbolab.it.png)

````
![Logo di TurboLab.it](https://turbolab.it/images/logo/turbolab.it.png)
````

````
[img]https://turbolab.it/images/logo/turbolab.it.png[/img]
````

Questo indirizzo segue la stagione: dal 1° dicembre al 17 gennaio mostra il logo natalizio, dal 20 marzo al 31 maggio quello primaverile, dal 1° giugno al 31 agosto quello estivo, dal 24 ottobre al 2 novembre quello di Halloween, il resto dell'anno quello di sempre (vedi *Logo di stagione*, più sotto). Il logo di sempre, tutto l'anno, è a `https://turbolab.it/images/logo/2013/turbolab.it-2013-finale-tiny.png`


## Icona TurboLab.it

![Icona di TurboLab.it](https://turbolab.it/images/logo/icon.png)

````
![Icona TurboLab.it](https://turbolab.it/images/logo/icon.png)
````

````
[img]https://turbolab.it/images/logo/icon.png[/img]
````


## Logo di stagione - images/logo/turbolab.it.png ➡ natalizio, primaverile, estivo, di Halloween o di sempre

`public/images/logo/turbolab.it.png` non è un file, ma un symlink fuori da git ([.gitignore](https://github.com/TurboLabIt/TurboLab.it/blob/main/.gitignore)) verso il logo della stagione:

- dal 1° dicembre al 17 gennaio, compresi: quello natalizio animato, `2013/turbolab.it-2013-base-natale-animated-tiny.png`
- dal 20 marzo al 31 maggio, compresi: quello primaverile animato, `2013/turbolab.it-2013-base-primavera-animated-tiny.png`
- dal 1° giugno al 31 agosto, compresi: quello estivo animato, `2013/turbolab.it-2013-base-estate-animated-tiny.png`
- dal 24 ottobre al 2 novembre, compresi: quello di Halloween, animato, `2013/turbolab.it-2013-base-halloween-animated-tiny.png`
- tutti gli altri giorni: quello di sempre, `2013/turbolab.it-2013-finale-tiny.png`

Lo crea [Command/LogoManagerCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/LogoManagerCommand.php), tramite [scripts/logo-manager.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/logo-manager.sh), che gira:

1. via cron nei giorni in cui il logo cambia (1° dicembre, 18 gennaio, 20 marzo, 1° giugno, 1° settembre, 24 ottobre, 3 novembre), a mezzanotte ([config/custom/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/cron)). ⚠️ Le date sono scritte sia lì sia nelle costanti del comando: vanno cambiate insieme
2. a ogni build ([scripts/build.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/build.sh)), quindi a ogni deploy e a ogni `zzcache`, tranne che in modalità `fast`, che salta la build

Il nuovo symlink è creato a parte e poi rinominato sopra al vecchio, così nessuna richiesta trova il logo mancante. Con `--dry-run`, il comando dice quale logo collegherebbe oggi e non tocca nulla.

L'indirizzo è quello dell'header e del footer del sito ([templates/base.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/base.html.twig)), del forum ([assets/styles/forum/logo.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/forum/logo.css)), delle e-mail, del feed RSS e dei dati strutturati degli articoli: cambiano tutti con la stagione.

⚠️ Il watermark delle immagini no: [Service/Image::WATERMARK_FILEPATH](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Image.php) punta al file del logo di sempre. Le copie delle immagini tengono il watermark finché il deploy non ne svuota la cache, quindi uno stagionale resterebbe ben oltre la stagione.

⚠️ Un logo di stagione è collegato anche se il file non esiste, per scelta (il comando lo segnala, ma non fallisce): finché non c'è, il logo è un'immagine rotta ovunque, e falliscono i test che controllano le immagini delle pagine (`BaseT::internalImagesChecker()`).

I quattro loghi animati sono PNG animati (APNG) di 468x80 px, come quello di sempre. Nella stessa cartella, di ognuno ci sono anche la versione grande e l'immagine fissa da cui nasce:

- natalizio: `turbolab.it-2013-base-natale-animated.png` (4964x800, 90 MB), da `turbolab.it-2013-base-natale.png`
- primaverile: `turbolab.it-2013-base-primavera-animated.png` (2468x398, 48 MB), da `turbolab.it-2013-base-primavera.png`
- estivo: `turbolab.it-2013-base-estate-animated.png` (4446x760, 82 MB), da `turbolab.it-2013-base-estate.png`
- di Halloween: `turbolab.it-2013-base-halloween-animated.png` (3686x594, 100 MB), da `turbolab.it-2013-base-halloween.png`

⚠️ Per averli in un'altra misura non basta un programma di grafica qualsiasi: con la trasparenza riscrive ogni fotogramma per intero, e il file pesa molte volte tanto (quelli piccoli stanno sotto i 150 KB). L'estensione resta `.png`, non `.apng`: nginx conosce solo la prima.

⚠️ Il peso di quelli piccoli conta: il logo si scarica insieme a CSS e font, a cui toglie banda, e ritarda l'LCP alla prima visita. Rispetto al logo di sempre (8 KB), simulando un telefono, 120-150 KB costano circa 0,1 secondi con un 4G veloce e 0,6-0,7 con uno lento; 550 KB costavano quasi mezzo secondo e più di due e mezzo.


## 🔗 Vedi anche

- [Gestione delle immagini caricate negli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md) — il watermark, e la cache delle copie che il deploy svuota
