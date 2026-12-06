<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class HdCartCleanupCronModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        $shop = $this->context->shop;
        $token = $_GET['token'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            $this->respond(405, ['erreur' => 'Méthode non autorisée.']);
        }
        if (!$this->module->active || !$this->module->cronEnabled($shop) || !is_string($token)
            || !hash_equals($this->module->cronToken($shop), $token)) {
            $this->respond(403, ['erreur' => 'Accès refusé.']);
        }
        try {
            $result = $this->module->cleanup($shop);
            $this->respond($result['erreurs'] ? 500 : 200, $result);
        } catch (Throwable $exception) {
            $this->respond(503, ['erreur' => 'Nettoyage indisponible ou interrompu.']);
        }
    }

    private function respond(int $status, array $response): void
    {
        http_response_code($status);
        exit(json_encode($response, JSON_UNESCAPED_UNICODE));
    }
}
