# [Encoding dei caratteri](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/encoding.md)

L'applicazione deve utilizzare **UTF-8** e **HTML5** ovunque sia possibile.

🛑 Dobbiamo evitare di **salvare a database** i caratteri trasformati nelle rispettive entity (`&egrave;` per `è` oppure `&eacute;` per `é`) se non è STRETTAMENTE indispensabile 🛑

Gli unici caratteri da trasformare in entity, **quando sono parte del contenuto editoriale e devono dunque essere mostrati esattamente così come digitati**, sono quelli con un significato speciale in HTML:

- `&` ➡ `&amp;`
- `<` ➡ `&lt;`
- `>` ➡ `&gt;`

Questo è il set minimo: se non vengono trasformati in entity, il parser non è poi in grado di capire se costituiscano istruzioni di markup oppure testo. Ad esempio:

- `<strong>` oppure `1 < 3 > 2`

`"` (`&quot;`) e `'` (`&apos;`) devono essere trasformate in entity SOLO quando sono contenuto editoriale e dobbiamo stamparli all'interno di un attributo HTML. Questo, generalmente, avviene solo in visualizzazione: a database queste entity non devono figurare.

Rispettando queste specifiche, l'HTML generato supera la [validazione W3C](https://validator.w3.org).


## Quando convertire

La regola da seguire è:

> the database should store the cleanest possible raw data: sanitize on input, escape on output

L'argomentazione è:

> it gives you the most flexibility when choosing how and where to output that data

Alla luce di questo, utilizziamo strategie differenti a seconda che il testo sia:

1. **testo semplice** che non deve contenere tag HTML - ad esempio: titoli e tag
2. **HTML vero e proprio** - ad esempio: abstract o body degli articoli


## Strategia 1: testo semplice (no-HTML)

> decode, store, encode-on-view

Quando l'utente esegue il submit del form da [/scrivi](https://turbolab.it/scrivi), il titolo del nuovo articolo viene POSTato esattamente così come digitato dall'utente (il browser non fa alcuna conversione):

````
Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
````

La strategia prevede di:

1. decodificare le entity in caratteri - non strettamente necessario in inserimento (lo è in modifica, v. seguito), ma gestisce comunque la circostanza in cui l'autore scriva volontariamente e letteralmente `per&ograve;`
2. salvare il testo a database as-is, inclusi eventuali tag `<script>`
3. in visualizzazione, per il tag `<title>` oppure `<h1>`: trasformare le entity minime (`&`, `&lt;`, `&gt;`)
4. in visualizzazione, per i tag come `<meta ... content="<title>"`: trasformare le entity minime, più `&quot;` e `&apos;`

---

Allo stesso modo: quando l'utente effettua il submit del titolo modificato, il testo viene POSTato esattamente così com'è (il browser non fa alcuna conversione). In questo caso, però, la trasformazione in entity era già stata svolta dall'applicazione. Riceveremo quindi:

````
Come mostrare un "messaggio" con 'JS': &lt;script&gt;alert("bòòm");&lt;/script&gt;
````

Applicando la stessa strategia di cui sopra, il testo verrà comunque salvato correttamente.


## Strategia 2: HTML vero e proprio

> purify, view-as-is

Qui non possiamo applicare la strategia precedente, perché abbiamo un misto di testo semplice e HTML. Solo il client conosce le semantiche "testo" oppure "tag HTML" di quanto POSTato:

````
<p>Per mostrare un "messaggio" in \'JS\', si usa: <tt>&lt;script&gt;alert(&quot;bòòm&quot;);&lt;/script&gt;</tt></p>
<p><img src="..."></p>
<p>Però, testo anche un XSS: <script>alert("bòòm");</script></p>
````

Ci limitiamo dunque a:

1. utilizzare [HTML Purifier](http://htmlpurifier.org/) per rimuovere i tag malformati o non permessi, compreso `<script>`
2. salvare il testo ottenuto a database
3. in visualizzazione: mostriamo il testo as-is


## Salvataggio

L'ingresso in salvataggio è sempre [TextProcessor](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/TextProcessor.php), con un metodo dedicato a ogni strategia:

- **Strategia 1** (titoli, tag): `processRawInputTitleForStorage()` — decodifica le entity (`HtmlProcessorBase::decode()`) e salva il testo grezzo
- **Strategia 2** (body dell'articolo): `processRawInputBodyForStorage()` — passa l'HTML in `HTMLPurifier`, dentro [HtmlProcessorForStorage](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/HtmlProcessorForStorage.php)

Entrambe le strategie normalizzano la "tipografia fine" ([Dictionary::FINE_TYPOGRAPHY_CHARS](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Dictionary.php)): tutte le lineette tipografiche (trattini Unicode, barra orizzontale, segno meno) diventano `-`, le virgolette curve e gli pseudo-apostrofi (accento acuto, prime, ecc.) diventano dritti e il non-breaking space diventa uno spazio normale — qualunque sia la grafia in ingresso: carattere UTF-8, entity con nome o riferimento numerico. Il backtick e le virgolette basse « » (richieste per le citazioni) restano intatti. In coda, vengono corretti gli errori d'accento sempre-sbagliati: `E'` a inizio frase → `È`, la parola `po'` ricostruita da qualsiasi refuso (`pò`, `pó`, `po` nudo — mai `Po` maiuscolo né `.po`), accenti sbagliati (`perchè` → `perché`, `nè` → `né`, `quì` → `qui`, …), accenti mancanti su parole inequivocabili (`piu` → `più`, `citta` → `città`, …), la scorciatoia vocale+apostrofo (`PIU'` → `PIÙ`, `pubblicita'` → `pubblicità`, …), l'elisione sbagliata davanti ai maschili (`un'altro` → `un altro`: cade solo l'apostrofo, la parola resta com'è digitata; lista chiusa `TextProcessor::ELISION_MASCULINE_WORDS` di sole parole senza alcuna lettura femminile — `un'utente`, `un'assistente` e gli aggettivi epiceni come `un'utile opzione` restano intatti) e — regole editoriali — ogni variante di `menù` → `menu`, più i nomi propri editoriali `internet` → `Internet`, `pasqua` → `Pasqua`, `ferragosto` → `Ferragosto` e `capodanno` → `Capodanno` quando sono ben delimitati (mai in URL, percorsi o dentro `<code>`; `natale` resta fuori lista: è anche l'aggettivo di "città natale"). Le liste (`TextProcessor::ACCENT_MISSPELLED_WORDS` / `ACCENT_MISSING_WORDS` / `ACCENT_SURROGATE_WORDS`) sono rigorosamente opt-in, mai a regola generale: `lacchè`, `onestà`, `giacche`, il `retro`, il fiume `Po` e i `'DONE'` citati nel codice restano intatti. Anti-regressione: [FineTypographyNormalizationTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/FineTypographyNormalizationTest.php).

Per ultime, le frecce digitate da tastiera diventano simboli: `->`, `-->` e `--->` diventano `→`, mentre `<-`, `<--` e `<---` diventano `←`. Se ne occupa [TextProcessor::replaceWithRealSymbols()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/TextProcessor.php), per entrambe le strategie. Vale solo se la freccia ha uno spazio da entrambi i lati, come nei percorsi dei menu (`Start -> Impostazioni`), anche dentro `<code>`, dove gli autori ne scrivono la maggior parte. Senza uno dei due spazi la freccia resta com'è, perché può essere codice (`$obj->metodo`, `<!-- ENDIF -->`), una freccia doppia (`HDMI <-> DVI`) o la freccia stessa, da sola nel suo `<code>`. I simboli non sono `➡` e `⬅` perché quelli sono anche emoji: chi legge da Windows vedrebbe un pulsante blu, mentre nell'editor, che usa altri font, sembrerebbero a posto. Un comando o una riga di configurazione con gli spazi attorno alla freccia va scritto in un blocco di codice (pulsante `Codice` dell'editor), che non viene mai toccato: è il caso di `alias /var/lib/mysql/ -> /media/sd/mysql-datadir/,` per AppArmor ([articolo #3363](https://turbolab.it/3363)). Gli articoli precedenti sono stati convertiti tutti insieme il 17 dicembre 2026, direttamente nel database e senza toccarne la data di aggiornamento, comprese le frecce senza spazi che erano chiaramente tali (`Strumenti->Opzioni`), lette una per una: quelle rimaste sono codice o frecce doppie.

⚠️ La sostituzione delle frecce deve restare dopo HTMLPurifier, e non può stare in `Dictionary::FINE_TYPOGRAPHY_CHARS`: quella lista vale anche dentro `<pre>` e viene applicata una prima volta all'HTML grezzo, dove sparirebbe anche il `-->` che chiude un commento, e HTMLPurifier scarterebbe tutto il testo che lo segue. Anti-regressione: [RealSymbolsTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/RealSymbolsTest.php).

I blocchi di codice `<pre>` (pulsante `Codice` dell'editor, permessi in ogni articolo) sono byte-significativi. La normalizzazione tipografica si applica anche lì, di proposito: virgolette curve e nbsp dentro un comando sono danni da incolla, e un comando deve funzionare quando il lettore lo copia. Tutti gli altri fixer testuali — collasso dei doppi spazi (dentro `<pre>` sono l'indentazione!), correzioni d'accento (`velocita` può essere un identificatore, `E'...'` una stringa PostgreSQL), frecce (`->` è un operatore in molti linguaggi), riparazioni legacy di `fixFormattingErrors()` (un blocco che inizia con `>>` diventerebbe `»`) — saltano i blocchi `<pre>` in blocco, tramite `HtmlProcessorBase::applyOutsidePreBlocks()`. HTMLPurifier invece vede **sempre** l'intero documento, `<pre>` compreso: la sanitizzazione non deve avere buchi. Il `<code>` interno può dichiarare il linguaggio (`class="language-*"`, evidenziato in pagina da highlight.js): i valori sono limitati da `Attr.AllowedClasses` a `HtmlProcessorForStorage::ALLOWED_CODE_LANGUAGES` — la stessa lista da cui il template costruisce il menu dell'editor (globale Twig `CodeLanguages` → `data-code-languages`), così l'editor non può offrire ciò che il purifier poi rimuoverebbe. Il default è nessuna classe = nessuna evidenziazione, e `class` resta un attributo del solo `<code>`. Anti-regressione: [CodeBlockStorageTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/CodeBlockStorageTest.php).


## Visualizzazione

I metodi PHP devono sempre ritornare il testo così-come-salvato. La gestione del rendering corretto è demandata a Twig:

- **Strategia 1** (titoli, tag): nulla da fare se non invocare il campo (es.: `{{ Article.title }}`)
- **Strategia 2** (HTML *sanitizzato*/fidato): usare `|raw` per mostrare l'HTML — es. `{{ Article.bodyForDisplay|raw }}`. `|raw` va usato **solo** su HTML sanitizzato/fidato — corpo dell'articolo (`bodyForDisplay`), corpo/abstract dei *badge* (set fisso *admin-seeded*), regole forum (`mainText`, corpo sanitizzato di un articolo), `content:encoded` (CDATA) del feed RSS — e **mai** su testo utente grezzo
- **Caso ibrido — abstract**: è memorizzato come HTML (Strategia 2) ma **mostrato come testo semplice** (meta description, liste). [Article::getAbstract()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php) fa `strip_tags` + `decode`, quindi si invoca **senza** `|raw` (`{{ Article.abstract }}`, auto-escape come la Strategia 1)

⚠️ **Testo fuori dai tag.** I body importati da TLI1 hanno molto testo fuori da ogni elemento (`<p></p>⏎Cercando in giro per il Web:⏎<ul>…`), e `bodyForDisplay` lo fa passare, come tutto il body, da `HtmlProcessorBase::parseHTML()`. Dalla 2.14 libxml ha un parser HTML5 riscritto che, con `LIBXML_HTML_NOIMPLIED`, scarta in silenzio ogni nodo di testo senza un elemento padre: il vecchio parser HTML4 lo metteva in un `<p>` implicito. Da giugno 2026 (PHP 8.5.7 / libxml 2.15.2) le pagine non lo mostravano più, e nemmeno l'editor, che si carica dallo stesso `bodyForDisplay`: il salvataggio successivo, anche solo del titolo, lo cancellava per sempre. Il 18/11/2026 erano 560 articoli pubblicati, con circa 200.000 parole nascoste. Ora `parseHTML()` analizza il body dentro un `<body>` esplicito, mette in un `<p>` ogni sequenza di contenuto inline che contiene testo (`implyParagraphs()`, come faceva libxml) e poi riporta tutto al primo livello, dove lo aspettano i chiamanti. Il salvataggio non cambia: lì `AutoFormat.AutoParagraph` di HTMLPurifier avvolge già il testo prima del parse. Anti-regressione: [ArticleBodyLooseTextTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticleBodyLooseTextTest.php).

---

Eccezione: phpBB salva a database i titoli e nomi già encodati:

````
Commenti a &quot;Ricevere &quot;TurboLab.it&quot; via email: Come dis/iscriversi dalla newsletter&quot;

TLITester&lt;img src=x onerror=alert(document.domain)&gt;
````

L'esempio sopra è, rispettivamente, il titolo di un *topic* (i commenti a un articolo) e uno username. I relativi metodi PHP ([Topic->getTitle()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/PhpBB/Topic.php) e [Post->getTitle()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/PhpBB/Post.php), [User->getUsername()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/User.php)) devono quindi decodificarli esplicitamente prima di ritornare.

Lo stesso valeva per i titoli dei video YouTube finché la lista arrivava dall'API `search`, che li restituisce già encodati (`NON SI CHIAMA &quot;CHIAVETTA USB&quot;!`): [YouTubeChannelApi](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php) li decodificava prima di ritornarli. Dal 2026-11 la lista arriva da `playlistItems`, che li restituisce grezzi (`NON SI CHIAMA "CHIAVETTA USB"!`), e YouTubeChannelApi li ritorna così come sono: decodificarli trasformerebbe in caratteri le entità che un titolo contiene davvero come testo (`&nbsp;`). In entrambi i casi ogni consumatore li encoda una volta sola: Twig nella homepage e nella newsletter, `htmlspecialchars` nel post Telegram. Anti-regressione: [YouTubeTitleEncodingTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/YouTubeTitleEncodingTest.php).


## Articolo e test

🔗 Esempio live su TLI: [Come svolgere test automatici su TurboLab.it](https://turbolab.it/1939)

I test su questo articolo vengono eseguiti in:

- [ArticleEditorTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticleEditorTest.php)
- [ArticleTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/ArticleTest.php)


## Riferimenti

- stackoverflow: [Store html entities in database?](https://stackoverflow.com/q/1970880/1204976)
- softwareengineering: [Should I HTML encode all output from my API?](https://softwareengineering.stackexchange.com/q/117512/165409)
- forum TLI: [phpBB come salva l'HTML a database?](https://turbolab.it/forum/viewtopic.php?t=13553)
