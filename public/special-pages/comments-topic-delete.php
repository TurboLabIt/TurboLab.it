<?php
// Deletes a comments topic. Topic::delete() calls it, from loopback only; the ID travels in the query string:
// clear && curl --insecure -X DELETE "https://dev0.turbolab.it/comments-topic-delete/?topic-id=XXXXX"

const TLI_PROJECT_DIR = '/var/www/turbolab.it/';

const THIS_SPECIAL_PAGE_PATH = "/comments-topic-delete/";
require TLI_PROJECT_DIR . 'public/special-pages/includes/00_begin.php';


tliAssertLoopbackOnly();

if( $_SERVER['REQUEST_METHOD'] !== 'DELETE' ) {
    tliHtmlResponse('This page requires the DELETE method', 405);
}

$topicId = $_GET['topic-id'] ?? null;
if( empty($topicId) ) {
    tliHtmlResponse('Invalid parameter', 400);
}

$topicId = (int)$topicId;

require TLI_PROJECT_DIR . 'public/special-pages/includes/10_phpbb_start.php';
require TLI_PROJECT_DIR . 'public/forum/includes/functions_admin.php';

// ensure the comments topic exists
tliGetCommentsTopicById($topicId);

delete_topics('topic_id', [$topicId]);

tliHtmlResponse("Topic $topicId deleted", 200);
