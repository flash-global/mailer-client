<?php

namespace Fei\Service\Mailer\Client;

use Fei\ApiClient\AbstractApiClient;
use Fei\ApiClient\ApiRequestOption;
use Fei\ApiClient\RequestDescriptor;
use Fei\ApiClient\Transport\BasicTransport;
use Fei\Service\Logger\Client\Logger;
use Fei\Service\Logger\Entity\Notification;
use Fei\Service\Mailer\Entity\Mail;
use Fei\Service\Mailer\Validator\MailValidator;
use Laminas\Json\Json;

/**
 * Class Mailer
 *
 * The option OPTION_LOG_MAIL_SENT has no declared property: setting it creates a dynamic property,
 * hence the AllowDynamicProperties attribute (dynamic properties are deprecated since PHP 8.2).
 *
 * @package Fei\Service\Mailer\Client
 */
#[\AllowDynamicProperties]
class Mailer extends AbstractApiClient
{

    const OPTION_CATCHALL_ADDRESS = 'catchallAddress';
    const OPTION_LOG_MAIL_SENT = 'logAllMailInfo';

    /**
     * @var string
     */
    protected $catchallAddress;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var array Supported encodings. Order matter.
     * @see http://php.net/manual/en/mbstring.supported-encodings.php
     */
    protected $encodings = array(
        'ASCII', 'UTF-8', 'Windows-1252', 'ISO-8859-15', 'ISO-8859-1', 'UCS-4', 'UCS-4BE', 'UCS-4LE', 'UCS-2',
        'UCS-2BE', 'UCS-2LE', 'UTF-32', 'UTF-32BE', 'UTF-32LE', 'UTF-16', 'UTF-16BE', 'UTF-16LE', 'UTF-7', 'UTF7-IMAP',
        'EUC-JP', 'SJIS', 'eucJP-win', 'SJIS-win', 'ISO-2022-JP', 'ISO-2022-JP-MS', 'CP932', 'CP51932', 'SJIS-mac',
        'JIS', 'JIS-ms', 'CP50220', 'CP50220raw', 'CP50221', 'CP50222', 'ISO-8859-2', 'ISO-8859-3', 'ISO-8859-4',
        'ISO-8859-5', 'ISO-8859-6', 'ISO-8859-7', 'ISO-8859-8', 'ISO-8859-9', 'ISO-8859-10', 'ISO-8859-13',
        'ISO-8859-14', 'byte2be', 'byte2le', 'byte4be', 'byte4le', 'BASE64', '7bit', '8bit', 'EUC-CN',  'CP936', 'HZ',
        'EUC-TW', 'CP950', 'BIG-5', 'EUC-KR', 'UHC', 'ISO-2022-KR', 'Windows-1251', 'CP866', 'KOI8-R', 'ArmSCII-8',
        'CP850'
    );

    /**
     * @var callable[]
     */
    protected $callbackBeforeValidation = array();

    /**
     * Transmit mails
     *
     * @param Mail  $mail
     * @param array $context
     *
     * @return bool|\Fei\ApiClient\ResponseDescriptor
     *
     * @throws \Exception
     */
    public function transmit(Mail $mail, array $context = array())
    {
        $this->executeCallbackBeforeValidation($mail);

        $notification = new Notification();
        $notification
            ->setNamespace('/mailer/client')
            ->setCategory(Notification::AUDIT)
            ->setContext($mail->getContext());

        $validator = new MailValidator();
        if (!$validator->validate($mail)) {
            if (empty($this->getLogger())) {
                throw new \LogicException(sprintf("Mail instance is not valid:\n%s", $validator->getErrorsAsString()));
            }

            $notification
                ->setMessage(sprintf(sprintf("Mail instance is not valid:\n%s", $validator->getErrorsAsString())))
                ->setLevel(Notification::LVL_ERROR);

            $this->getLogger()->notify($notification);

            return false;
        }

        // handle recipient rerouting if needed
        if ($catchall = $this->getOption(self::OPTION_CATCHALL_ADDRESS)) {
            $recipients = $mail->getRecipients();
            $cc = $mail->getCc();
            $bcc = $mail->getBcc();

            $info = '**************************************************' . PHP_EOL;
            $info .= 'Original recipients: ' . "\t" . implode(', ', $recipients) . PHP_EOL;
            if ($cc) {
                $info .= 'Original cc: ' . "\t" . implode(', ', $cc) . PHP_EOL;
            }
            if ($bcc) {
                $info .= 'Original bcc: ' . "\t" . implode(', ', $bcc) . PHP_EOL;
            }
            $info .= '**************************************************' . PHP_EOL;

            if ($mail->getTextBody()) {
                $mail->setTextBody($info . $mail->getTextBody());
            }
            if ($mail->getHtmlBody()) {
                $mail->setHtmlBody($info . $mail->getHtmlBody());
            }

            $mail->setSubject('[Caught] ' . $mail->getSubject());
            $mail->clearRecipients();
            $mail->clearCc();
            $mail->clearBcc();

            $mail->setRecipients(array($catchall));
        }

        $mail = $this->toUtf8($mail);

        $request = new RequestDescriptor();

        Json::$useBuiltinEncoderDecoder = true;

        try {
            $encoded = Json::encode($mail);
        } catch (\Exception $e) {
            throw new \LogicException(
                sprintf('Unable to serialize mail: %s', $e->getMessage()),
                $e->getCode(),
                $e
            );
        }

        $request->addBodyParam('mail', $encoded);

        if (!empty($context)) {
            try {
                $encoded = Json::encode($context);
            } catch (\Exception $e) {
                throw new \LogicException(
                    sprintf('Unable to serialize context: %s', $e->getMessage()),
                    $e->getCode(),
                    $e
                );
            }

            $request->addBodyParam('context', $encoded);
        }

        $request->setUrl($this->buildUrl('/api/mails'));
        $request->setMethod('POST');

        if (null === $this->getTransport()) {
            $this->setTransport(new BasicTransport());
        }

        $notification = new Notification();
        $notification
            ->setNamespace('/mailer/client')
            ->setCategory(Notification::AUDIT)
            ->setContext($mail->getContext());

        try {
            $response = $this->send($request, ApiRequestOption::NO_RESPONSE);
        } catch (\Exception $e) {
            if ($this->getLogger() instanceof Logger) {
                $notification
                    ->setMessage(sprintf('Failed to sent mail (%s)', $e->getMessage()))
                    ->setLevel(Notification::LVL_ERROR);

                $this->getLogger()->notify($notification);
            }

            throw $e;
        }

        if (!$response && $this->getLogger() instanceof Logger) {
            $notification
                ->setMessage('Failed to sent mail')
                ->setLevel(Notification::LVL_ERROR);

            $this->getLogger()->notify($notification);
        }

        return $response;
    }

    /**
     * Get logger client instance
     *
     * @return Logger
     */
    public function getLogger()
    {
        return $this->logger;
    }

    /**
     * Set logger client instance
     *
     * @param Logger $logger
     *
     * @return $this
     */
    public function setLogger(Logger $logger)
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Get CallbackBeforeValidation
     *
     * @return \callable[]
     */
    public function getCallbackBeforeValidation()
    {
        return $this->callbackBeforeValidation;
    }

    /**
     * Add a callback to be executed before validation.
     * The function or method accepts a Mail instance as parameter
     *
     * function (Mail $mail) {
     *     // Do some stuff with Mail instance
     * }
     *
     * @param callable $callable
     *
     * @return $this
     */
    public function addCallbackBeforeValidation(callable $callable)
    {
        $this->callbackBeforeValidation[] = $callable;

        return $this;
    }

    /**
     * Add a callback to be executed before validation in first position
     *
     * @param callable $callable
     *
     * @return $this
     */
    public function addFirstCallbackBeforeValidation(callable $callable)
    {
        array_unshift($this->callbackBeforeValidation, $callable);

        return $this;
    }

    /**
     * Clear the registered callback stack
     *
     * @return $this
     */
    public function clearCallbackBeforeValidation()
    {
        $this->callbackBeforeValidation = array();

        return $this;
    }

    /**
     * Execute registered callbacks
     *
     * @param Mail $mail
     */
    protected function executeCallbackBeforeValidation(Mail $mail)
    {
        foreach ($this->getCallbackBeforeValidation() as $callback) {
            $callback($mail);
        }
    }

    /**
     * Convert Mail properties content to UTF-8
     *
     * @param Mail $mail
     *
     * @return Mail
     */
    protected function toUtf8(Mail $mail)
    {
        if (!$this->isUtf8($mail->getSubject())) {
            $mail->setSubject($this->convertStrToUtf8($mail->getSubject()));
        }

        if (!$this->isUtf8($mail->getTextBody())) {
            $mail->setTextBody($this->convertStrToUtf8($mail->getTextBody()));
        }

        if (!$this->isUtf8($mail->getHtmlBody())) {
            $mail->setHtmlBody($this->convertStrToUtf8($mail->getHtmlBody()));
        }

        $mail->setSender($this->convertArrayToUtf8($mail->getSender()));
        $mail->setRecipients($this->convertArrayToUtf8($mail->getRecipients()));
        $mail->setCc($this->convertArrayToUtf8($mail->getCc()));
        $mail->setBcc($this->convertArrayToUtf8($mail->getBcc()));

        return $mail;
    }

    /**
     * Tells if string is UTF-8 encoding
     *
     * @param $str
     *
     * @return bool
     */
    protected function isUtf8($str)
    {
        return mb_check_encoding((string) $str, 'UTF-8');
    }

    /**
     * Convert string to UTF-8
     *
     * @param $str
     *
     * @return mixed|string
     */
    protected function convertStrToUtf8($str)
    {
        $encoding = $this->detectEncoding($str);
        if ($encoding === false) {
            throw new \LogicException(sprintf('Unable to detect encoding of `%s`', $str));
        }

        if ($encoding != 'UTF-8') {
            return mb_convert_encoding($str, 'UTF-8', $encoding);
        }

        return $str;
    }

    /**
     * Detect the encoding of a string the way mb_detect_encoding($str, $this->encodings, true) did before PHP 8.1:
     * the first encoding of the list accepting the string wins (order matter). Since PHP 8.1 that function returns
     * the "most probable" encoding of the list instead, which converts Western European strings as if they were
     * Japanese or Cyrillic.
     *
     * @param string $str
     *
     * @return string|false
     */
    protected function detectEncoding($str)
    {
        foreach ($this->encodings as $encoding) {
            if (strcasecmp($encoding, 'Windows-1252') === 0) {
                // Before PHP 8.1, Windows-1252 was only detected for strings made of bytes 0x80 to 0x9F
                $match = preg_match('/\A[\x80-\x9F]+\z/', $str) === 1;
            } else {
                $match = mb_check_encoding($str, $encoding);
            }

            if ($match) {
                return $encoding;
            }
        }

        return false;
    }

    /**
     * Convert array content in UTF-8
     *
     * @param array $array
     *
     * @return array
     */
    protected function convertArrayToUtf8(array $array)
    {
        $converted = array();
        foreach ($array as $key => $value) {
            if (!is_int($key) && !$this->isUtf8($key)) {
                $key = $this->convertStrToUtf8($key);
            }

            if (!is_array($value)) {
                if (!$this->isUtf8($value)) {
                    $value = $this->convertStrToUtf8($value);
                }
            }

            $converted[$key] = $value;
        }

        return $converted;
    }
}
