<?php

// Answers with what it received, for CurlTransportTest.
if ($_SERVER['REQUEST_URI'] === '/slow') {
    sleep(2);
}
if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: /elsewhere', true, 302);
}
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => array_change_key_case(getallheaders()),
    'body' => file_get_contents('php://input'),
]);
