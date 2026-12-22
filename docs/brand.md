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

Questo indirizzo segue la stagione: dal 1° dicembre al 9 gennaio mostra il logo natalizio, il resto dell'anno quello di sempre (vedi *Logo di stagione*, più sotto). Il logo di sempre, tutto l'anno, è a `https://turbolab.it/images/logo/2013/turbolab.it-2013-finale-tiny.png`


## Icona TurboLab.it

![Icona di TurboLab.it](https://turbolab.it/images/logo/icon.png)

````
![Icona TurboLab.it](https://turbolab.it/images/logo/icon.png)
````

````
[img]https://turbolab.it/images/logo/icon.png[/img]
````


## Logo di stagione - images/logo/turbolab.it.png ➡ natalizio o di sempre

`public/images/logo/turbolab.it.png` non è un file, ma un symlink fuori da git ([.gitignore](https://github.com/TurboLabIt/TurboLab.it/blob/main/.gitignore)) verso il logo della stagione:

- dal 10 gennaio al 30 novembre, compresi: quello di sempre, `2013/turbolab.it-2013-finale-tiny.png`
- dal 1° dicembre al 9 gennaio: quello natalizio animato, `2013/turbolab.it-2013-base-natale-animated-tiny.png`

Lo crea [Command/LogoManagerCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/LogoManagerCommand.php), tramite [scripts/logo-manager.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/logo-manager.sh), che gira:

1. via cron il 1° dicembre e il 10 gennaio, a mezzanotte ([config/custom/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/cron))
2. a ogni build ([scripts/build.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/build.sh)), quindi a ogni deploy e a ogni `zzcache`, tranne che in modalità `fast`, che salta la build

Il nuovo symlink è creato a parte e poi rinominato sopra al vecchio, così nessuna richiesta trova il logo mancante. Con `--dry-run`, il comando dice quale logo collegherebbe oggi e non tocca nulla.

L'indirizzo è quello dell'header e del footer del sito ([templates/base.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/base.html.twig)), del forum ([assets/styles/forum/logo.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/forum/logo.css)), delle e-mail, del feed RSS e dei dati strutturati degli articoli: cambiano tutti con la stagione.

⚠️ Il watermark delle immagini no: [Service/Image::WATERMARK_FILEPATH](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Image.php) punta al file del logo di sempre. Le copie delle immagini tengono il watermark finché il deploy non ne svuota la cache, quindi uno natalizio resterebbe ben oltre la stagione.

⚠️ Il logo natalizio è collegato anche se il file non esiste, per scelta (il comando lo segnala, ma non fallisce): finché non c'è, il logo è un'immagine rotta ovunque, e falliscono i test che controllano le immagini delle pagine (`BaseT::internalImagesChecker()`).

Il logo natalizio animato è un PNG animato (APNG) di 468x80 px, come quello di sempre, ridotto da `turbolab.it-2013-base-natale-animated.png` (4964x800, 90 MB), nella stessa cartella insieme all'immagine fissa da cui nasce, `turbolab.it-2013-base-natale.png`. ⚠️ Per averlo in un'altra misura non basta un programma di grafica qualsiasi: con la trasparenza riscrive ogni fotogramma per intero, e il file pesa molte volte tanto (questo sta in 338 KB). L'estensione resta `.png`, non `.apng`: nginx conosce solo la prima.


## 🔗 Vedi anche

- [Gestione delle immagini caricate negli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md) — il watermark, e la cache delle copie che il deploy svuota
