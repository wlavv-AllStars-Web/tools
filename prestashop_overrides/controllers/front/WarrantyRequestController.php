<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class WarrantyRequestController extends FrontController
{
    private const ASD_SHOP_ID = 3;
    private const MAX_FILES = 5;
    private const IMAGE_MAX_BYTES = 10485760;
    private const VIDEO_MAX_BYTES = 52428800;
    private const TEMP_FILE_TTL = 14400;

    public $php_self = 'warrantyrequest';
    public $ssl = true;
    public $auth = true;
    public $guestAllowed = false;

    public function init()
    {
        parent::init();

        if ((int) $this->context->shop->id !== self::ASD_SHOP_ID) {
            header('HTTP/1.1 404 Not Found');
            exit;
        }
    }

    public function setMedia()
    {
        parent::setMedia();
        $this->registerStylesheet('asd-warranty-request', 'assets/css/warranty-request.css', ['media' => 'all', 'priority' => 200]);
        $this->registerJavascript('asd-warranty-request', 'assets/js/warranty-request.js', ['position' => 'bottom', 'priority' => 200]);
    }

    public function initContent()
    {
        parent::initContent();

        $this->context->smarty->assign([
            'warranty_request_url' => $this->context->link->getPageLink($this->php_self, true),
            'warranty_form_token' => $this->getFormToken(),
            'recaptcha_site_key' => defined('_RECAPTCHA_ASD_KEY_') ? _RECAPTCHA_ASD_KEY_ : '',
            'warranty_countries' => $this->getCountries(),
        ]);
        $this->setTemplate('warranty-request.tpl');
    }

    public function postProcess()
    {
        $action = (string) Tools::getValue('action_job');
        if ($action === '') {
            return;
        }

        if (!$this->context->customer->isLogged()) {
            $this->json(['success' => false, 'error_code' => 'authentication_required'], 401);
        }

        if (!$this->isValidFormToken((string) Tools::getValue('warranty_token'))) {
            $this->json(['success' => false, 'error_code' => 'invalid_request'], 403);
        }

        if ($action === 'warrantyUploadFile') {
            $this->uploadFile();
        }
        if ($action === 'warrantyDeleteFile') {
            $this->deleteFile();
        }
        if ($action === 'form_warrantyRequest') {
            $this->submitRequest();
        }
    }

    private function submitRequest()
    {
        $required = ['order_ref', 'brand_name', 'product_name', 'part_number', 'category_name', 'purchase_date', 'issue_text', 'full_name', 'email', 'phone', 'country'];
        $values = [];
        $missing = [];
        foreach ($required as $field) {
            $values[$field] = trim((string) Tools::getValue($field));
            if ($values[$field] === '') {
                $missing[] = $field;
            }
        }
        if ($missing) {
            $this->json(['success' => false, 'error_code' => 'missing_fields', 'missing_fields' => $missing], 422);
        }
        if (!Validate::isEmail($values['email']) || !Validate::isDate($values['purchase_date'])) {
            $this->json(['success' => false, 'error_code' => 'invalid_fields'], 422);
        }
        if (!$this->verifyRecaptcha((string) Tools::getValue('g-recaptcha-response'))) {
            $this->json(['success' => false, 'error_code' => 'recaptcha_failed'], 422);
        }

        $tokens = json_decode((string) Tools::getValue('warranty_file_tokens', '[]'), true);
        $tokens = is_array($tokens) ? array_values(array_unique(array_filter($tokens, 'is_string'))) : [];
        if (!$tokens) {
            $this->json(['success' => false, 'error_code' => 'media_required'], 422);
        }
        if (count($tokens) > self::MAX_FILES) {
            $this->json(['success' => false, 'error_code' => 'too_many_files'], 422);
        }

        try {
            $zipPath = $this->createZip($tokens, $values);
        } catch (Exception $e) {
            $this->json(['success' => false, 'error_code' => 'files_unavailable'], 422);
        }

        $vars = [
            '{order_ref}' => $values['order_ref'],
            '{brand_name}' => $values['brand_name'],
            '{product_name}' => $values['product_name'],
            '{part_number}' => $values['part_number'],
            '{category_name}' => $values['category_name'],
            '{purchase_date}' => $values['purchase_date'],
            '{issue_text}' => nl2br(Tools::safeOutput($values['issue_text'])),
            '{full_name}' => $values['full_name'],
            '{email}' => $values['email'],
            '{phone}' => $values['phone'],
            '{country}' => $values['country'],
        ];
        $attachment = ['path' => $zipPath, 'name' => basename($zipPath), 'mime' => 'application/zip'];
        $sent = Mail::Send(
            (int) $this->context->language->id,
            'warranty_request',
            'Warranty Request: ' . $values['order_ref'],
            $vars,
            'sales@autosportdistribution.com',
            'Warranty Request',
            null,
            null,
            $attachment,
            null,
            _PS_MAIL_DIR_,
            false,
            null,
            null,
            $values['email']
        );
        @unlink($zipPath);
        $this->deleteTokens($tokens);

        if (!$sent) {
            $this->json(['success' => false, 'error_code' => 'mail_failed'], 500);
        }
        $this->json(['success' => true]);
    }

    private function uploadFile()
    {
        $this->sweepTemporaryFiles();
        if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            $this->json(['success' => false, 'error_code' => 'upload_failed'], 422);
        }
        $file = $_FILES['file'];
        $size = (int) $file['size'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $imageMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $videoMimes = ['video/mp4', 'video/quicktime', 'video/webm'];
        if ((!in_array($mime, $imageMimes, true) && !in_array($mime, $videoMimes, true))
            || (in_array($mime, $imageMimes, true) && $size > self::IMAGE_MAX_BYTES)
            || (in_array($mime, $videoMimes, true) && $size > self::VIDEO_MAX_BYTES)) {
            $this->json(['success' => false, 'error_code' => 'invalid_file'], 422);
        }

        $token = bin2hex(random_bytes(24));
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $file['name']);
        $target = $this->getTemporaryDirectory() . $token . '__' . ($name ?: 'attachment');
        if (!move_uploaded_file($file['tmp_name'], $target)) {
            $this->json(['success' => false, 'error_code' => 'upload_failed'], 500);
        }
        $this->json(['success' => true, 'token' => $token, 'name' => $name]);
    }

    private function deleteFile()
    {
        $this->deleteTokens([(string) Tools::getValue('file_token')]);
        $this->json(['success' => true]);
    }

    private function createZip(array $tokens, array $values)
    {
        if (!class_exists('ZipArchive')) {
            throw new Exception('ZipArchive is unavailable.');
        }
        $files = [];
        foreach ($tokens as $token) {
            $path = $this->getTemporaryPath($token);
            if (!$path) {
                continue;
            }
            $files[] = $path;
        }
        if (!$files) {
            throw new Exception('No uploaded files available.');
        }

        $directory = _PS_UPLOAD_DIR_ . 'warranty/';
        if (!is_dir($directory) && !@mkdir($directory, 0750, true)) {
            throw new Exception('Cannot create archive directory.');
        }
        $safeReference = preg_replace('/[^A-Za-z0-9_-]/', '_', $values['order_ref']);
        $path = $directory . $safeReference . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception('Cannot create archive.');
        }
        $zip->addFromString('details.txt', $this->buildDetails($values));
        foreach ($files as $file) {
            $zip->addFile($file, preg_replace('/^[a-f0-9]{48}__/', '', basename($file)));
        }
        $zip->close();

        return $path;
    }

    private function buildDetails(array $values)
    {
        $lines = ['Warranty request', '================', ''];
        foreach ($values as $key => $value) {
            $lines[] = ucfirst(str_replace('_', ' ', $key)) . ': ' . $value;
        }
        return implode("\n", $lines) . "\n";
    }

    private function verifyRecaptcha($token)
    {
        if ($token === '' || !defined('_RECAPTCHA_ASD_SECRET_KEY_') || !function_exists('curl_init')) {
            return false;
        }
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_POSTFIELDS => ['secret' => _RECAPTCHA_ASD_SECRET_KEY_, 'response' => $token, 'remoteip' => Tools::getRemoteAddr()]]);
        $response = curl_exec($ch);
        curl_close($ch);
        $data = json_decode((string) $response);
        return !empty($data->success) && ($data->action ?? '') === 'warranty_request' && (float) ($data->score ?? 0) >= 0.5;
    }

    private function getFormToken()
    {
        if (empty($this->context->cookie->asd_warranty_form_token)) {
            $this->context->cookie->asd_warranty_form_token = bin2hex(random_bytes(32));
        }
        return (string) $this->context->cookie->asd_warranty_form_token;
    }

    private function isValidFormToken($token)
    {
        return $token !== '' && !empty($this->context->cookie->asd_warranty_form_token)
            && hash_equals((string) $this->context->cookie->asd_warranty_form_token, $token);
    }

    private function getTemporaryDirectory()
    {
        $directory = _PS_UPLOAD_DIR_ . 'warranty_tmp/';
        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }
        return $directory;
    }

    private function getTemporaryPath($token)
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $matches = glob($this->getTemporaryDirectory() . $token . '__*');
        return $matches && is_file($matches[0]) ? $matches[0] : null;
    }

    private function deleteTokens(array $tokens)
    {
        foreach ($tokens as $token) {
            $path = $this->getTemporaryPath((string) $token);
            if ($path) {
                @unlink($path);
            }
        }
    }

    private function sweepTemporaryFiles()
    {
        foreach (glob($this->getTemporaryDirectory() . '*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - self::TEMP_FILE_TTL) {
                @unlink($file);
            }
        }
    }

    private function getCountries()
    {
        return Db::getInstance()->executeS(
            'SELECT c.id_country, cl.name FROM `' . _DB_PREFIX_ . 'country` c INNER JOIN `' . _DB_PREFIX_ . 'country_lang` cl ON cl.id_country = c.id_country AND cl.id_lang = ' . (int) $this->context->language->id . ' WHERE c.active = 1 ORDER BY cl.name'
        ) ?: [];
    }

    private function json(array $data, $status = 200)
    {
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode($data));
    }
}
