<?php
/**
 * Garanti BBVA API Store - OAuth Callback URL
 *
 * Portal uygulama tanımında Callback URL zorunlu ve token isteğindeki redirect_uri ile aynı olmalı.
 * client_credentials akışında banka token'ı bu adrese POST eder ve buranın yanıtını
 * token isteğinin yanıtı olarak çağırana döndürür. Bu yüzden gelen gövde aynen geri döndürülür.
 * Kayıt tutulmaz, dosyaya/loga yazılmaz.
 *
 * @author ÖRNEK Soft
 * @version 1.1
 */

$govde = (string)file_get_contents('php://input');
$tur = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'json') !== false || ($govde !== '' && $govde[0] === '{')
    ? 'application/json'
    : 'application/x-www-form-urlencoded';

header("Content-Type: $tur; charset=utf-8");
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
http_response_code(200);
echo $govde !== '' ? $govde : json_encode(['durum' => 'ok']);
