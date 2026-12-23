<?php
namespace Plugin\AlipayF2f\library;

use Illuminate\Support\Facades\Http;

class AlipayF2F
{
    private $appId;
    private $privateKey;
    private $alipayPublicKey;
    private $signType = 'RSA2';
    public $bizContent;
    public $method;
    public $notifyUrl;
    public $response;

    public function verify($data): bool
    {
        if (is_string($data)) {
            parse_str($data, $data);
        }
        // F-G-01-06: a callback without a usable signature fails closed
        // instead of raising an undefined-key warning.
        $sign = $data['sign'] ?? null;
        if (!is_string($sign) || $sign === '') {
            return false;
        }
        unset($data['sign']);
        unset($data['sign_type']);
        // F-G-01-12: buildQuery() performs the canonical sort itself.
        $data = $this->buildQuery($data);
        $res = "-----BEGIN PUBLIC KEY-----\n" .
            wordwrap($this->alipayPublicKey, 64, "\n", true) .
            "\n-----END PUBLIC KEY-----";
        // F-G-01-07/11: signType is fixed to RSA2, so the SHA1 branch was
        // unreachable dead code; verify with SHA256 only. The configured
        // key is parsed first and an unusable key fails closed -- the
        // previous openssl_free_key(openssl_get_publickey(...)) threw a
        // TypeError on an invalid key, escaping notify()'s failure path.
        $publicKey = openssl_get_publickey($res);
        if ($publicKey === false) {
            return false;
        }
        $verified = (openssl_verify($data, base64_decode($sign), $publicKey, OPENSSL_ALGO_SHA256) === 1);
        openssl_free_key($publicKey);
        return $verified;
    }

    public function setBizContent($bizContent = [])
    {
        $this->bizContent = json_encode($bizContent);
    }

    public function setMethod($method)
    {
        $this->method = $method;
    }

    public function setAppId($appId)
    {
        $this->appId = $appId;
    }

    public function setPrivateKey($privateKey)
    {
        $this->privateKey = $privateKey;
    }

    public function setAlipayPublicKey($alipayPublicKey)
    {
        $this->alipayPublicKey = $alipayPublicKey;
    }

    public function setNotifyUrl($url)
    {
        $this->notifyUrl = $url;
    }

    public function send()
    {
        // F-G-01-08: bounded wait, and the signed parameters travel in
        // the POST form body (the official SDK transport) instead of a
        // GET query string that proxies and access logs would record.
        $raw = Http::connectTimeout(5)->timeout(15)->asForm()
            ->post('https://openapi.alipay.com/gateway.do', $this->buildParam())->body();
        $response = json_decode($raw, true);
        $resKey = str_replace('.', '_', $this->method) . '_response';
        if (!isset($response[$resKey]))
            throw new \Exception('从支付宝请求失败');
        // FIX-P11 (F-G-01-23): when the Alipay platform public key is
        // configured and the gateway response carries a signature, verify
        // it over the raw response-node JSON before trusting any field
        // (including qr_code). Fund confirmation never relied on this
        // response — it goes through notify() with RSA verification —
        // but a forged gateway response must not mint a QR code either.
        $sign = $response['sign'] ?? null;
        if (is_string($this->alipayPublicKey) && trim($this->alipayPublicKey) !== '') {
            // Once a platform public key is configured, verification is
            // mandatory: a response without a usable signature fails
            // closed instead of slipping through unverified.
            $nodeJson = is_string($sign) && $sign !== ''
                ? $this->extractResponseNodeJson($raw, $resKey)
                : null;
            if ($nodeJson === null || !$this->verifyNodeJson($nodeJson, $sign)) {
                throw new \Exception('支付宝响应验签失败');
            }
        }
        $response = $response[$resKey];
        // F-G-01-09: tolerate an incomplete gateway payload without
        // undefined-key warnings or an empty exception message.
        if (($response['msg'] ?? null) !== 'Success')
            throw new \Exception($response['sub_msg'] ?? $response['msg'] ?? '从支付宝请求失败');
        $this->response = $response;
    }

    /** Raw JSON text of the "<method>_response" node, exactly as signed. */
    private function extractResponseNodeJson(string $raw, string $resKey): ?string
    {
        $needle = '"' . $resKey . '"';
        $pos = strpos($raw, $needle);
        if ($pos === false) {
            return null;
        }
        $start = strpos($raw, '{', $pos + strlen($needle));
        if ($start === false) {
            return null;
        }
        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($raw);
        for ($i = $start; $i < $length; $i++) {
            $ch = $raw[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($raw, $start, $i - $start + 1);
                }
            }
        }
        return null;
    }

    private function verifyNodeJson(string $nodeJson, string $sign): bool
    {
        $res = "-----BEGIN PUBLIC KEY-----\n" .
            wordwrap($this->alipayPublicKey, 64, "\n", true) .
            "\n-----END PUBLIC KEY-----";
        $key = openssl_get_publickey($res);
        if ($key === false) {
            return false;
        }
        // F-G-01-11: RSA2 only (see verify()); the SHA1 arm was dead.
        return openssl_verify($nodeJson, base64_decode($sign), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public function getQrCodeUrl()
    {
        $response = $this->response;
        if (!isset($response['qr_code']))
            throw new \Exception('获取付款二维码失败');
        return $response['qr_code'];
    }

    public function getResponse()
    {
        return $this->response;
    }

    public function buildParam(): array
    {
        $params = [
            'app_id' => $this->appId,
            'method' => $this->method,
            'charset' => 'UTF-8',
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'biz_content' => $this->bizContent,
            'version' => '1.0',
            '_input_charset' => 'UTF-8'
        ];
        if ($this->notifyUrl)
            $params['notify_url'] = $this->notifyUrl;
        ksort($params);
        $params['sign'] = $this->buildSign($this->buildQuery($params));
        return $params;
    }

    public function buildQuery($query)
    {
        if (!$query) {
            throw new \Exception('参数构造错误');
        }
        //将要 参数 排序
        ksort($query);

        //重新组装参数
        $params = array();
        foreach ($query as $key => $value) {
            // F-G-01-12: Alipay's canonical signing string excludes
            // empty-valued parameters; keeping them made legitimate
            // callbacks carrying empty optional fields fail verification
            // (fail-closed, but a false rejection of real payments).
            if ($value === null || $value === '') {
                continue;
            }
            $params[] = $key . '=' . $value;
        }
        $data = implode('&', $params);
        return $data;
    }

    private function buildSign(string $signData): string
    {
        // FIX-P4 (F-G-01-29/11): normalize every accepted private-key
        // shape -- single-line base64, multi-line base64 body, or a
        // full PEM block -- before rebuilding the PEM. Previously a
        // key containing newlines left $p_key empty and produced a
        // PEM with an empty body, so signing always failed.
        $rawKey = trim((string) $this->privateKey);
        $keyHeader = str_contains($rawKey, 'BEGIN RSA PRIVATE KEY')
            ? 'RSA PRIVATE KEY'
            : (str_contains($rawKey, 'BEGIN PRIVATE KEY') ? 'PRIVATE KEY' : 'RSA PRIVATE KEY');
        $keyBody = preg_replace('/-----BEGIN [A-Z ]+-----/', '', $rawKey);
        $keyBody = preg_replace('/-----END [A-Z ]+-----/', '', (string) $keyBody);
        $keyBody = preg_replace('/\s+/', '', (string) $keyBody);
        $p_key = $keyBody === '' ? [] : str_split($keyBody, 64);
        $privateKey = "-----BEGIN {$keyHeader}-----\n" . implode("\n", $p_key);
        $privateKey = $privateKey . "\n-----END {$keyHeader}-----";

        //私钥
        $privateId = openssl_pkey_get_private($privateKey, '');
        if ($privateId === false) {
            // Fail as a clean exception instead of letting openssl_sign()
            // raise a TypeError on a false key handle.
            throw new \Exception('支付宝私钥配置无效');
        }

        // 签名 (F-G-01-11: RSA2 only; the SHA1 arm was unreachable dead code)
        $signature = '';
        openssl_sign($signData, $signature, $privateId, OPENSSL_ALGO_SHA256);

        openssl_free_key($privateId);

        //加密后的内容通常含有特殊字符，需要编码转换下
        $signature = base64_encode($signature);
        return $signature;
    }
}
