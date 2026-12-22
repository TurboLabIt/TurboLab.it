# [Commenti agli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md)

I commenti agli articoli **sono topic del forum phpBB**: si riusa così tutto il sistema-forum (posting, moderazione, BBCode, allegati, rank, notifiche, anti-spam).


## Modello: un articolo ➡ un topic nel forum commenti

Ogni articolo è collegato a **un** topic nel forum dedicato ai commenti ([`Forum::ID_COMMENTS`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Entity/PhpBB/Forum.php)) tramite il campo `Article.commentsTopic` (FK `comments_topic_id` ➡ `topic_id`, vedi [`CommentsTopicableEntityTrait`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Trait/CommentsTopicableEntityTrait.php)).

All'interno di quel topic:

- il primo post è un segnaposto che mostra titolo, spotlight e abstract dell'articolo
- i commenti veri sono le successive risposte

Il topic lo crea Symfony, con una query SQL (`TopicRepository::insertNewRow()`). Le Entity di phpBB sono però in sola lettura: le modifiche successive al primo post passano dalle *special page* (vedi sotto).


## Conteggio commenti

`Article::getCommentsNum()` − 1 (si scala il primo post segnaposto) = numero di commenti. Il valore è letto live dal topic (`topic_posts_approved`).

- nelle liste (home, archivio, ...) è renderizzato server-side
- sulla pagina articolo dello specifico articolo è invece sempre caricato in modo asincrono, insieme alla registrazione della visita ([`visit-on-load.js`](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/visit-on-load.js) ➡ odometer su `.tli-comments-num-target`)


## Ciclo di vita del topic dei commenti

1. **Creazione segnaposto** — [`ArticleEditor::createCommentsTopicPlaceholder()`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/ArticleEditor.php), chiamato a ogni salvataggio e a ogni cambio di stato: se l'articolo non ha ancora un topic e [`Article::isCommentsTopicAllowed()`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php) lo consente, ne crea uno con un corpo provvisorio, e lo collega. Il topic nasce già approvato, e il suo primo post mostra l'articolo a nome dell'autore: per questo si apre
    - alla pubblicazione, per tutti
    - già in *Pronto e finito* (lo stato 3, `READY_FOR_REVIEW`) solo se **ogni** autore è fidato ([`User::isTrustedAuthor()`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/User.php)): fa parte dello staff (`isEditor()`), oppure ha almeno 2 articoli già pubblicati negli ultimi 6 mesi. Altrimenti un nuovo utente scavalcherebbe l'approvazione che phpBB richiede ai suoi primi messaggi ([issue #126](https://github.com/TurboLabIt/TurboLab.it/issues/126)). Basta un co-autore nuovo per aspettare la pubblicazione: il post mostra titolo, spotlight e abstract, che ogni co-autore può modificare. Test: [CommentsTopicModerationBypassTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/CommentsTopicModerationBypassTest.php)
2. **Marcatura "da aggiornare"** — al salvataggio, `ArticleEditor::save()` imposta `commentsTopicNeedsUpdate = YES` (stati `NO`/`YES`/`NEVER` dell'enum [`CommentsTopicNeedsUpdate`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Enum/CommentsTopicNeedsUpdate.php); `NEVER` esclude permanentemente l'articolo dalla sincronizzazione)
3. **Sincronizzazione (via [cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/cron))** — `comment-topics-update.sh` ➡ [`CommentTopicsUpdateCommand`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/CommentTopicsUpdateCommand.php): per ogni articolo `YES`, fa una POST alla special page `comments-topic-update/` per riallineare il primo post, poi riporta lo stato a `NO`. La POST porta titolo, corpo BBCode (da [`article/comments-topic.bbcode.twig`](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/comments-topic.bbcode.twig)), primo autore e ID del topic: i soli parametri che la special page legge, come verifica [tests/Forum/CommentTopicsUpdateTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/CommentTopicsUpdateTest.php), che fa girare il comando senza mock e controlla anche il post nel forum. Nello stesso giro azzera i riferimenti orfani (articoli che puntano a un topic non più esistente ➡ `commentsTopic = NULL`)
4. **Eliminazione dell'articolo** — `ArticleEditor::delete()`: se il topic non ha risposte, viene anch'esso eliminato. Se ha già delle risposte (`postNum > 1`) viene conservato


## Le special page

Tre [special page](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md#special-page---gli-script-che-girano-dentro-phpbb), gli script che girano nel contesto di phpBB:

- **[comments.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/comments.php)** — `GET /ajax/commenti/{id}`, pubblica: renderizza l'HTML dei commenti di un topic. Verifica che il topic sia approvato, appartenga a `ID_COMMENTS` e non sia in `ID_OFFLIMIT`; seleziona tutte le risposte approvate tranne il primo post, le arricchisce (rank, allegati, data "amichevole", BBCode renderizzato) e restituisce un frammento HTML con i link *Rispondi* / *Rispondi citando*
- **[comments-topic-update.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/comments-topic-update.php)** — `POST /comments-topic-update/`, solo da `127.0.0.1`: riallinea titolo e primo post del topic all'articolo, impersonando il primo autore (System, se l'articolo non ne ha) per la durata di `submit_post()`, poi ripristina l'utente di sessione; un fixup SQL manuale sistema i campi `topic_*poster*` che `submit_post` non aggiorna. L'autore segue così il topic, con una sola riga in `phpbb_topics_watch` (vedi sotto)
- **[comments-topic-delete.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/comments-topic-delete.php)** — `DELETE /comments-topic-delete/`, solo `127.0.0.1`: elimina il topic con `delete_topics()`

> ⚠️ **Visibilità dei commenti** — `comments.php` filtra le risposte su `post_visibility = ITEM_APPROVED`. In passato filtrava anche `post_delete_time = 0`, ed era sbagliato: phpBB scrive `post_delete_time`/`post_delete_user` a ogni transizione di visibilità, inclusa l'approvazione di un post uscito dalla coda di moderazione (i primi post dei nuovi utenti). Quel filtro faceva quindi sparire dalle pagine articolo i commenti *approvati* dei nuovi utenti — che però restavano visibili nel forum, perché phpBB per il display guarda solo `post_visibility`.

> ⚠️ **Una sola iscrizione dell'autore al topic** — `comments-topic-update.php` passa a `submit_post()` `notify` = `true`, perché l'autore segue il topic del suo articolo, e `submit_post()` aggiunge una riga a `phpbb_topics_watch` ogni volta che `notify_set` è falso: la tabella non ha chiavi che rifiutino un doppione. Fino al 2026-11-29 la pagina lo passava sempre falso, e ogni sincronizzazione aggiungeva una copia (sulla copia di produzione di dev0: 575 coppie utente/topic doppie, 3.595 righe, 75 di System sul topic della newsletter). phpBB de-duplica i destinatari, quindi nessuno riceveva notifiche doppie. Ora la pagina legge prima se l'autore segue già il topic, come fa `posting.php`, e la riga conta qualunque sia il suo `notify_status`: un'iscrizione fermata da [`UserRepository::updateSubscriptions()`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/PhpBB/UserRepository.php) per un indirizzo che rimbalza (`NOTIFY_NO`: niente notifiche fino alla prossima visita del topic) resta ferma, mentre la copia `NOTIFY_YES` di ogni sincronizzazione le riattivava. 🛑 `notify` resta `true`: con `notify_set` vero e `notify` falso `submit_post()` cancella l'iscrizione, ma solo se il forum invia e-mail (`email_enable`, acceso in produzione e spento su dev0), quindi su dev0 non si vedrebbe. I doppioni già presenti li toglie la migrazione [`Version20261129192511`](https://github.com/TurboLabIt/TurboLab.it/blob/main/migrations/Version20261129192511.php), al deploy: una riga per coppia. Se le copie non concordano vince `NOTIFY_NO`: phpBB aggiunge un'iscrizione come `NOTIFY_YES` e cambia tutte le copie di un utente insieme, quindi le discordanti sono sempre le più recenti, aggiunte da una sincronizzazione dopo che le altre erano passate a `NOTIFY_NO` (notifica già inviata, o indirizzo che rimbalza). Senza il bug, la riga sarebbe `NOTIFY_NO`. Test: [tests/Forum/CommentTopicsUpdateTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/CommentTopicsUpdateTest.php).


## Caricamento lato-client

Sulla pagina articolo ([`assets/js/comments.js`](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/comments.js), entry point `article`):

1. il box `.post-comments-list` si carica tramite lazy-load quando entra nel viewport: `GET` all'URL in `data-comments-loading-url` (l'endpoint `/ajax/commenti/{id}`)
2. l'HTML restituito viene iniettato così com'è via `.html()` (same-origin verificato lato JS). Attenzione: non è tutto "HTML phpBB fidato" — il corpo dei commenti e gli allegati sì (via `generate_text_for_display` / `parse_attachments`), ma lo username viene *escaped* da `comments.php` stesso con [`HtmlProcessorBase::encode()`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/HtmlProcessorBase.php)

Se i commenti sono `0`, `getCommentsAjaxLoadingUrl()` restituisce `null` e nessuna chiamata viene effettuata.


## 🔗 Vedi anche

- [Integrazione con il forum](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md)
- [Utenti, phpBB e sola-lettura da Symfony](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/users.md)
- [Integrazione issue GitHub](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/bug.md) — stesso pattern di scrittura su phpBB tramite special page
