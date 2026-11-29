<?php
// Rewrites the first post of a comments topic, as its author. CommentTopicsUpdateCommand calls it, from loopback only:
// clear && curl --insecure -X POST --form-string "post-title=Test" --form-string "post-body=Test" -F "author-id=XXXX" -F "topic-id=XXXXX" https://dev0.turbolab.it/comments-topic-update/

const TLI_PROJECT_DIR = '/var/www/turbolab.it/';

const THIS_SPECIAL_PAGE_PATH = "/comments-topic-update/";
require TLI_PROJECT_DIR . 'public/special-pages/includes/00_begin.php';


tliAssertLoopbackOnly();

if( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
    tliHtmlResponse('This page requires the POST method', 405);
}

$postTitle  = $_POST['post-title'] ?? null;
$postBody   = $_POST['post-body'] ?? null;
$authorId   = $_POST['author-id'] ?? null;
$topicId    = $_POST['topic-id'] ?? null;

foreach([&$postTitle, &$postBody, &$authorId, &$topicId] as &$var) {

    $var = trim($var ?? '');
    if( empty($var) ) {
        tliHtmlResponse('Invalid parameter', 400);
    }
}

foreach([$authorId, $topicId] as $idInput) {

    if( preg_match('/^[1-9]+[0-9]*$/', $idInput) !== 1 ) {
        tliHtmlResponse('Invalid parameter', 400);
    }
}

require TLI_PROJECT_DIR . 'public/special-pages/includes/10_phpbb_start.php';
/**
 * phpBB's globals, set by the require above
 * @var \phpbb\db\driver\driver_interface $db
 * @var \phpbb\user $user
 * @var \phpbb\auth\auth $auth
 */

// prepare for storage
$message_parser = new parse_message($postBody);
$message_parser->parse(true, true, true);

$topic      = tliGetTopicById($topicId);
$post       = tliGetPostById($topic['topic_first_post_id']);
$forum      = tliGetForumById($topic['forum_id']);
$postAuthor = tliGetUserById($authorId);

// does the author already watch the topic? posting.php asks the same before submit_post(), which adds a watch row
// whenever notify_set is false: the table has no key to refuse a copy, and until 2026-11-29 every sync added one.
// Any status counts, so a watch EmailBounceManager stopped (NOTIFY_NO) stays stopped
$result = $db->sql_query_limit('
    SELECT topic_id FROM ' . TOPICS_WATCH_TABLE . '
    WHERE topic_id = ' . (int)$topic['topic_id'] . ' AND user_id = ' . (int)$postAuthor['user_id'], 1
);
$isAuthorWatching = !empty( $db->sql_fetchfield('topic_id') );
$db->sql_freeresult($result);

$data = [
    'post_id'   => $post['post_id'],
    'topic_id'  => $topic['topic_id'],
    'forum_id'  => (int)$post['forum_id'],

    'topic_title'               => $postTitle,
    'topic_posts_approved'      => (int)$topic['topic_posts_approved'],
    'topic_posts_unapproved'    => (int)$topic['topic_posts_unapproved'],
    'topic_posts_softdeleted'   => (int)$topic['topic_posts_softdeleted'],
    'topic_first_post_id'       => (int)$topic['topic_first_post_id'],
    'topic_last_post_id'        => (int)$topic['topic_last_post_id'],

    'forum_name'    => $forum['forum_name'],
    'post_subject'  => $postTitle,

    'poster_id'         => (int)$authorId,
    'post_username'     => '',

    'icon_id'           => 7,
    'enable_sig'        => false,
    'post_edit_locked'  => 1,

    // message + parsing info (fixes: message_md5)
    'message'           => $message_parser->message,
    'message_md5'       => md5($message_parser->message),
    'bbcode_uid'        => $message_parser->bbcode_uid,
    'bbcode_bitfield'   => $message_parser->bbcode_bitfield,
    'bbcode_options'    => 7, // bbcode + smilies + urls all enabled
    'enable_bbcode'     => true,
    'enable_smilies'    => true,
    'enable_urls'       => true,
    'enable_indexing'   => true,

    'post_edit_reason'  => '',
    'post_edit_user'    => null,

    'force_approved_state'  => true,
    'force_visibility'      => true,

    // the author watches the topic: submit_post() adds the row only when there is none. Never notify false: with
    // notify_set true it deletes the watch, and only when the board sends e-mails (prod), so dev0 would never show it
    'notify'        => true,
    'notify_set'    => $isAuthorWatching,
];

// submit_post() runs as the author: save the session user's state, then restore it.
// Copying $user or $auth would only copy a reference to the same object, and restore nothing
$sessionUserData    = $user->data;
$sessionUserIp      = $user->ip;

$user->data = array_merge($user->data, $postAuthor);
$auth->acl($user->data);
$user->ip = '0.0.0.0';

$arrPoll = [];
$result = submit_post('edit', $postTitle,  $postAuthor['username'] ?? '', POST_NORMAL, $arrPoll, $data);

$user->data = $sessionUserData;
$user->ip   = $sessionUserIp;
$auth->acl($user->data);


// submit_post can't update all the fields => manual fixup via SQL is required
if( $topic['topic_last_poster_id'] == 1 ) {

    $lastPosterId       = $postAuthor["user_id"];
    $lastPosterName     = $postAuthor["username"];
    $lastPosterColour   = $postAuthor["user_colour"];

} else {

    $lastPosterId       = $topic['topic_last_poster_id'];
    $lastPosterName     = $topic['topic_last_poster_name'];
    $lastPosterColour   = $topic['topic_last_poster_colour'];
}

$arrTopicUpdateParams = [
    'topic_poster'              => $postAuthor['user_id'],
    'topic_first_poster_colour' => $postAuthor['user_colour'],

    'topic_last_poster_id'      => $lastPosterId,
    'topic_last_poster_name'    => $lastPosterName,
    'topic_last_poster_colour'  => $lastPosterColour
];

$sqlTopicUpdate =
    'UPDATE ' . TOPICS_TABLE . ' SET ' .
        $db->sql_build_array('UPDATE', $arrTopicUpdateParams) .
    ' WHERE topic_id = ' . $topic['topic_id'];

$db->sql_query($sqlTopicUpdate);


$postUrl = TLI_SITE_URL . "/forum/" . str_ireplace(['../', './'], '', $result);
tliHtmlResponse($postUrl, 200);
