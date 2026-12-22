# [Gestione utenti](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/users.md)

Gli utenti registrati a TurboLab.it sono conservati nella tabella `phpbb_users`, all'interno del database dedicato al forum (`turbolab_it_forum`). Quando un utente "si registra al sito", in realtà, si "registra al forum", tramite il flusso di registrazione proprio di phpBB.

Il sito deve quindi integrare la tabella `phpbb_users` di phpBB e il relativo sistema di login.

Il requisito è che gli utenti possano eseguire login/logout sia dal sito, sia dal forum.


## Integrazione della tabella `phpbb_users` con il sito

Per accedere alla tabella degli utenti dal sito:

1. l'applicazione mappa la tabella `phpbb_users` tramite [Entity/User](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Entity/PhpBB/User.php) e relativo [UserRepository](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/PhpBB/UserRepository.php). È [TLINamingStrategy](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Doctrine/TLINamingStrategy.php) a puntare ogni Entity di `src/Entity/PhpBB/` sul database del forum (`turbolab_it_forum.phpbb_…`)
2. per evitare che le migration agiscano sulla tabella di phpBB (come avverrebbe con qualsiasi altra Entity), la tabella è esclusa tramite [config/packages/doctrine.yaml](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/packages/doctrine.yaml) (parametro `schema_filter` + `schema_ignore_classes`)
3. dal sito, le Entity di phpBB si leggono soltanto: `Topic`, `Post` e `Forum` sono mappate `readOnly: true`, quindi un `flush()` non ne salva mai le modifiche. `User` non può esserlo, perché l'iscrizione alla newsletter (`setAllowMassEmail()`) si salva tramite lei. Le poche altre scritture sono query SQL nei repository (`TopicRepository::insertNewRow()` crea il topic dei commenti, `UserRepository::updateSubscriptions()` ferma le notifiche a chi ha un'email che non funziona) oppure passano da una [special page](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md#special-page---gli-script-che-girano-dentro-phpbb)

In una prima implementazione si era tentato di [usare una *view*](https://github.com/TurboLabIt/TurboLab.it/commit/15d60324d2027e404dcbb102a876295f4b5bb74a#diff-9e8d1f28092b733b6d0067fdf5c74d12980ec1ba992f9cd74d3259980aba02d7) al posto di accedere alla tabella `phpbb_users` direttamente. Ma non è possibile creare *foreign key* verso una view, e quindi l'elemento *Author* delle relazioni non era referenziabile con garanzia di *integrità referenziale*.


## Analisi del sistema di login di phpBB

Quando l'utente apre una pagina del forum per la prima volta, senza essere loggato, il client riceve tre cookie (il cui prefisso è personalizzabile da `ACP -> General -> Cookie settings`):

- `_k`: è la `session_key` (un *secret*). Valorizzata a `null` fino a quando l'utente non si logga abilitando l'opzione "remember me"
- `_sid`: è la `session_id`, salvata nella tabella `phpbb_sessions`. Viene generato immediatamente e assegnato al client al primo caricamento di pagina del forum, anche se il client non fa login
- `_u`: è lo `user_id` dell'utente. Valorizzato a `1` (utente `Anonymous`) fino a quando il client non esegue login

L'utente può [eseguire login](https://turbolab.it/forum/ucp.php?mode=login) tramite username e password, attivando o disattivando le opzioni:

- `Ricordami` (default: disattivato)
- `Nascondi il mio stato per questa sessione` (default: disattivato)

Dopo il login, i cookie vengono modificati in questo modo:

- `_k`: viene valorizzato solo se l'utente ha attivato "Ricordami", altrimenti resta vuoto
- `_sid`: viene generato un nuovo valore, e quello vecchio viene rimosso dal db
- `_u`: diviene lo `user_id` dell'utente loggato

Relativamente al cookie `_k`, è importante notare che:

- il cookie contiene il *valore* della chiave
- il corrispondente record nella tabella `phpbb_sessions_keys` conserva il suo MD5

Per verificare da linea di comando: `echo -n 'aaabbbccc' | md5sum`.


## Login da sito tramite username e password

Per consentire il login da sito tramite username e password dobbiamo:

1. mostrare al client un form da compilare per effettuare il submit delle credenziali verso il backend
2. utilizzare le credenziali fornite per effettuare login su phpBB
3. istanziare la sessione utente di Symfony

Il login via phpBB è implementabile seguendo [📚 phpBB3 Cross-site Sessions Integration](https://www.phpbb.com/support/docs/en/3.0/kb/article/phpbb3-cross-site-sessions-integration/). Non è però possibile integrare questo codice in un controller Symfony, perché genera l'errore

> Fatal error: Declaration of Symfony\Component\DependencyInjection\ContainerBuilder::compile() must be compatible with Symfony\Component\DependencyInjection\Container::compile(): void in /var/www/turbolab.it/public/forum/vendor/symfony/dependency-injection/ContainerBuilder.php on line 763

Bisogna quindi impiegare un file PHP indipendente: [public/special-pages/login.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/login.php), che possiamo poi esporre come `https://turbolab.it/ajax/login` tramite [config/custom/nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf).

Tale file:

- esegue login con le funzioni proprie di phpBB
- se l'utente NON ha spuntato "Remember me" ➡ genera il cookie custom `tli-login-no-remember-me-workaround`, con validità di sessione, da utilizzare come "passport"

⚠️ Limite noto, non ancora corretto: chi ha nello username uno dei caratteri `&`, `<`, `>` o `"` può fare login solo dal forum. phpBB conserva gli username codificati (`&lt;`), mentre `login.php` passa a `$auth->login()` lo username così come è stato digitato, e il login fallisce. Il form del forum lo codifica prima con `htmlspecialchars($username, ENT_COMPAT, 'UTF-8')`.

Tale soluzione, da sola, consente di istanziare la sessione utente di phpBB ed eseguire login al forum dal sito, ma non è sufficiente ad istanziare la sessione utente di Symfony necessaria al sito stesso.


## Login al sito

L'ideale per integrare la sessione utente di phpBB sul sito sarebbe [📚 phpBB3 Sessions Integration](https://www.phpbb.com/support/docs/en/3.0/kb/article/phpbb3-sessions-integration/). Ma c'è lo stesso problema di compatibilità che genera il "fatal error" citato sopra.

Facciamo allora affidamento sui cookie di phpBB (`_sid`, `_u` (e `_k`, se c'è)) e un [📚 custom authenticator Symfony](https://symfony.com/doc/current/security/custom_authenticator.html):

1. [config/packages/security.yaml](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/packages/security.yaml) definisce come `custom_authenticator` del *firewall* `tli_phpbb_cookies` l'autenticatore [Security/phpBBCookiesAuthenticator](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Security/phpBBCookiesAuthenticator.php)
2. tale autenticatore si attiva su tutte le route, tranne quelle elencate in `AUTH_IGNORED_ROUTES` ([Trait/phpBBCookiesAuthenticatorTrait](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Trait/phpBBCookiesAuthenticatorTrait.php)): immagini, feed, redirect, risposte uguali per tutti. Lì l'utente risulta sempre non-loggato. L'elenco contiene nomi esatti e non prefissi, per scelta: una route dimenticata esegue solo un'autenticazione di troppo, mentre una elencata per sbaglio risponderebbe a un utente loggato come a un anonimo, senza alcun errore
3. quando l'autenticatore si attiva, prova a leggere i valori dai cookie di login

Il *firewall* è `stateless: true`: i cookie di phpBB sono l'unica fonte del login, riletti a ogni richiesta, e la sessione Symfony non lo conserva. ⚠️ Deve restare così: quando il token stava in sessione, Symfony ricaricava l'utente senza i suoi gruppi (vedi [Ruoli](#ruoli---dai-gruppi-di-phpbb)), lo credeva cambiato e, a ogni richiesta, sloggava i membri del team/staff e svuotava i loro token CSRF ([🪲 #56](https://github.com/TurboLabIt/TurboLab.it/issues/56)). I fondatori del forum ne erano esenti, perché a loro il ruolo arriva da `user_type`: con un loro account il problema non si riproduceva.

Se è presente il cookie `_k` che phpBB scrive solo in caso venga spuntata l'opzione "Remember me" ➡ [UserRepository::findOneByUserIdAndAutologinKey()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/PhpBB/UserRepository.php) cerca in `phpbb_sessions_keys` la chiave (il suo MD5) dell'utente `_u`, come fa phpBB stesso in `session_create()`. Il cookie `_sid` deve esserci, ma il suo valore non viene cercato in `phpbb_sessions`: senza `_sid` phpBB ignora `_u` e `_k` (`session_begin()`), e il sito fa lo stesso. La chiave non vale se il forum non consente il "Ricordami" (`allow_autologin` = 0), né se è stata usata l'ultima volta più di `max_autologin_time` giorni fa (quando è impostato).

⚠️ Il `_sid` di un login con "Ricordami" punta spesso a una sessione che non esiste più: la *garbage collection* di phpBB (`session_gc()`, ogni ora dal cron del forum) cancella da `phpbb_sessions` ogni sessione inattiva da più di `session_length` (86400 secondi su TLI, un giorno), comprese quelle con "Ricordami", e il tempo di una sessione lo aggiornano solo le pagine di phpBB (il forum e le *special page*, come i commenti), mai quelle del sito. Quando riceve un `_sid` morto con una chiave valida, phpBB crea una nuova sessione e manda al browser un nuovo `_sid` e un nuovo `_k`. Fino al 2026-12-21 il sito cercava anche la sessione del `_sid`: chi non apriva una pagina del forum da un giorno risultava non loggato sul sito, e tornava loggato dopo averne aperta una. Test: [RememberMeLoginTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/RememberMeLoginTest.php), [RememberMeLoginNeedsSessionCookieTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/RememberMeLoginNeedsSessionCookieTest.php) (senza il cookie `_sid` la chiave non autentica).

Se NON è presente il cookie `_k` ➡ viene letto il cookie `tli-login-no-remember-me-workaround` e, se i valori contenuti corrispondono a quelli presenti in `_sid` e `_u`, viene eseguita una query direttamente sulle tabelle di phpBB utilizzandoli come parametri di ricerca.

Se i cookie di login mancano, o non corrispondono, l'autenticatore cancella `tli-login-no-remember-me-workaround`. La cancellazione deve indicare lo stesso `path` (`/`) e lo stesso dominio con cui il cookie è stato impostato: senza `path`, il browser la applica solo alla cartella della pagina che la invia (`/cerca` per `/cerca/prova`) e il cookie resta, fino alla chiusura del browser. Per questo impostazione e cancellazione leggono le stesse opzioni, `NO_REMEMBER_ME_COOKIE_OPTIONS` di [Trait/phpBBCookiesAuthenticatorTrait](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Trait/phpBBCookiesAuthenticatorTrait.php).

Le query sono in [UserRepository](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/PhpBB/UserRepository.php). Se viene trovato un match, la funzione istanzia e ritorna un oggetto [Entity/User](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Entity/PhpBB/User.php) e l'utente viene autenticato.

⚠️⚠️⚠️️ La limitazione è che, se l'utente esegue login da phpBB senza spuntare "Ricordami", non viene impostato né il cookie `_k`, né il cookie `tli-login-no-remember-me-workaround` ➡ Il sito non ha informazioni sufficienti per verificare le credenziali e istanziare la sessione utente ➡ **L'utente risulta loggato su phpBB, ma non sul sito** ([🪲 #90](https://github.com/TurboLabIt/TurboLab.it/issues/90), [🪲 #88](https://github.com/TurboLabIt/TurboLab.it/issues/88)).

Per gestire questa limitazione, si potrebbe fare affidamento sui soli cookie `_sid` e `_u`, senza bisogno di `_k`? No, perché il primo è *leaky* (l'URL di logout, ad esempio, è `ucp.php?mode=logout&sid=39...83`, e i link interni, a volte, vengono mostrati come `viewforum.php?f=6&sid=49...50`) e il secondo [è pubblico](https://turbolab.it/forum/memberlist.php?mode=viewprofile&u=2). phpBB lo fa, mitigando il problema con check aggiuntivi su IP di provenienza del client e user-agent, ma è una soluzione poco robusta.

Manteniamo dunque questa limitazione, alla luce del fatto che:

- la issue non è bloccante (basta eseguire login di nuovo al sito una sola volta per essere loggati)
- **consigliavamo già prima di attivare sempre "Ricordami" per evitare disconnessioni durante la navigazione**

Per incoraggiare gli utenti a spuntare l'opzione "Remember me", [la casella è ora spuntata di default](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/forum.js) (`$("#autologin").prop("checked", true)` nell'entry point `forum`).


## Ruoli - dai gruppi di phpBB

I ruoli non sono salvati da nessuna parte: li ricava [User::getRoles()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Entity/PhpBB/User.php) dai gruppi dell'utente nel forum:

- fondatori del forum (`user_type` 3) e gruppo `ADMINISTRATORS` ➡ `ROLE_ADMIN` e `ROLE_EDITOR`
- gruppi `TLI-Staff` e `GLOBAL_MODERATORS` ➡ `ROLE_EDITOR`, cioè `isEditor()`: i membri del team/staff

⚠️ I gruppi arrivano con il login: li carica l'autenticatore. Un `User` ottenuto in un altro modo, per esempio l'autore di un articolo, non ne ha nessuno, e `isEditor()` risponde `false` anche per un amministratore. Vanno prima caricati con `UserRepository::getGroupNames()`, come fa [User::isTrustedAuthor()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/User.php).


## Logout

Se l'utente esegue [logout dal forum](https://turbolab.it/forum/ucp.php?mode=logout), phpBB invalida i cookie di login => quando il sito prova a leggerli, l'autenticazione fallisce.

Se l'utente esegue logout dal sito (il pulsante "Esci (logout)" della userbar: un form POST a `/logout` col token CSRF `logout`; una GET non fa nulla):

1. il firewall `tli_phpbb_cookies` risponde alla route `_logout_tli_phpbb_cookies`, creata dal route loader del security bundle, e lancia `LogoutEvent`, che [Security/phpBBCookiesAuthenticator](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Security/phpBBCookiesAuthenticator.php) ascolta con `onLogout()`
2. `onLogout()` inoltra i cookie del browser alla special page [logout.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/logout.php) (`POST /ajax/logout/`, solo da loopback), che chiama `session_kill()` di phpBB: spariscono la riga in `phpbb_sessions` e la autologin key del "ricordami". Se la *garbage collection* ha già cancellato la sessione del `_sid`, phpBB ne crea prima una nuova dalla chiave (cambiando la chiave) e poi le cancella entrambe
3. se dopo quella chiamata la chiave del "ricordami" con cui il sito ha riconosciuto l'utente autentica ancora, `onLogout()` richiama `logout.php` con cookie costruiti dal sito: l'ID utente, la chiave e un `_sid` casuale, che per phpBB è il caso della sessione già cancellata. Serve perché phpBB legge gli stessi cookie a modo suo (se il `_sid` è quello di una sessione viva non guarda la chiave, e il suo filtro sull'input può cambiare un valore che il sito ha preso com'era): coi cookie del browser può non trovare nessuno da sloggare
4. `removeAllCookies()` cancella tutti i cookie, compresi quelli di phpBB, e il firewall rimanda alla home: senza cookie, l'utente si ritrova non-loggato

Test: [LogoutKillsPhpBBSessionTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/LogoutKillsPhpBBSessionTest.php) (sessione phpBB terminata, cookie scaduti; chiave cancellata anche quando la sessione non c'era più, e quando phpBB non trova quel login nei cookie del browser), [LogoutCsrfTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/LogoutCsrfTest.php) (solo un POST same-origin esegue il logout).
