<?php
/**
 * Handler de Contacto Seguro.
 * MODO: Solo Email (Base de Datos en TODO)
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// 1. Cargar dependencias y configuración centralizada
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Response.php';

require __DIR__ . '/PHPMailer/src/Exception.php';
require __DIR__ . '/PHPMailer/src/PHPMailer.php';
require __DIR__ . '/PHPMailer/src/SMTP.php';

// 2. Responder preflight OPTIONS y restringir a POST
Response::handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Response::error('Método no permitido', 405);
}

/**
 * Rate limiting por IP tolerante a fallos (máx. 5 envíos cada 15 min).
 * Si el hosting restringe escritura en el directorio temporal, registra el aviso y continúa.
 */
function checkRateLimit(int $maxRequests = 5, int $windowSeconds = 900): void {
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $hash = hash('sha256', 'asisve_contact_' . $ip);
        $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . "rl_{$hash}.json";
        $now = time();

        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return;
        }

        if (@flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            $timestamps = json_decode($raw ?: '[]', true);
            if (!is_array($timestamps)) {
                $timestamps = [];
            }

            $timestamps = array_values(array_filter(
                $timestamps,
                function ($ts) use ($now, $windowSeconds) {
                    return is_int($ts) && ($now - $ts) < $windowSeconds;
                }
            ));

            if (count($timestamps) >= $maxRequests) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
                Response::error('Has enviado demasiados mensajes en poco tiempo. Inténtalo de nuevo en unos minutos.', 429);
            }

            $timestamps[] = $now;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($timestamps));
            fflush($fp);
            @flock($fp, LOCK_UN);
        }

        @fclose($fp);
    } catch (\Throwable $e) {
        error_log('Rate limit warning: ' . $e->getMessage());
    }
}

function cleanSingleLine($value): string {
    if (!is_string($value)) {
        return '';
    }
    // Eliminar saltos de línea y caracteres de control para prevenir inyección de cabeceras
    $cleaned = preg_replace('/[\r\n\x00-\x1F\x7F]+/u', ' ', $value);
    return trim($cleaned ?? '');
}

function escapeHtml(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function strLenUtf8(string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

// 3. Extraer datos (JSON o FormData)
$input_raw = file_get_contents('php://input');
$input = json_decode($input_raw ?: '', true);

if (!is_array($input)) {
    $input = $_POST;
}

// 4. Protección antibots (Honeypot)
if (!empty($input['_honeypot'] ?? '')) {
    Response::json(true, '¡Mensaje enviado correctamente!');
}

// 5. Limpieza y validación estricta en servidor
$nombre   = cleanSingleLine($input['nombre'] ?? '');
$emailRaw = cleanSingleLine($input['email'] ?? '');
$email    = filter_var($emailRaw, FILTER_VALIDATE_EMAIL);
$asunto   = cleanSingleLine($input['Asunto'] ?? '');
$mensaje  = trim(is_string($input['Mensaje'] ?? null) ? $input['Mensaje'] : '');
$phone    = cleanSingleLine($input['phone'] ?? '');
$cp       = cleanSingleLine($input['codigopostal'] ?? '');

if ($nombre === '' || !$email || $asunto === '' || $mensaje === '') {
    Response::error('Por favor, rellena todos los campos obligatorios correctamente.');
}

if (strLenUtf8($nombre) < 3 || strLenUtf8($nombre) > 120) {
    Response::error('El nombre debe tener entre 3 y 120 caracteres.');
}

if (strLenUtf8($asunto) < 5 || strLenUtf8($asunto) > 150) {
    Response::error('El asunto debe tener entre 5 y 150 caracteres.');
}

if (strLenUtf8($mensaje) < 10 || strLenUtf8($mensaje) > 1000) {
    Response::error('El mensaje debe tener entre 10 y 1000 caracteres.');
}

if ($phone !== '' && (strLenUtf8($phone) > 30 || !preg_match('/^\+?[0-9\s-]{9,30}$/', $phone))) {
    Response::error('El número de teléfono no tiene un formato válido.');
}

if ($cp !== '' && !preg_match('/^[0-9]{5}$/', $cp)) {
    Response::error('El código postal debe tener exactamente 5 dígitos.');
}

// 6. Rate limiting por IP tras validar que es un intento real
checkRateLimit(5, 900);

// 7. Envío mediante PHPMailer
$mail = new PHPMailer(true);

try {
    $mail->isSMTP();
    $mail->Host       = Config::SMTP_HOST;
    $mail->SMTPAuth   = true;
    $mail->Username   = Config::SMTP_USER;
    $mail->Password   = Config::getSmtpPass();
    $mail->SMTPSecure = (Config::SMTP_PORT === 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = Config::SMTP_PORT;
    $mail->CharSet    = 'UTF-8';

    $mail->setFrom(Config::SMTP_FROM, Config::SMTP_NAME);
    $mail->addAddress(Config::SMTP_USER);
    $mail->addReplyTo($email, $nombre);

    $mail->isHTML(true);
    $mail->Subject = '[Web Contacto] ' . $asunto;

    $safeNombre  = escapeHtml($nombre);
    $safeEmail   = escapeHtml($email);
    $safePhone   = escapeHtml($phone ?: 'No proporcionado');
    $safeCp      = escapeHtml($cp ?: 'No proporcionado');
    $safeAsunto  = escapeHtml($asunto);
    $safeMensaje = nl2br(escapeHtml($mensaje));

    $mail->Body = "
        <div style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
            <h2 style='color: #004687; border-bottom: 2px solid #004687; padding-bottom: 10px;'>Nuevo Mensaje desde la Web</h2>
            <p><strong>Remitente:</strong> {$safeNombre}</p>
            <p><strong>Email:</strong> <a href='mailto:{$safeEmail}'>{$safeEmail}</a></p>
            <p><strong>Teléfono:</strong> {$safePhone}</p>
            <p><strong>C.P.:</strong> {$safeCp}</p>
            <p><strong>Asunto:</strong> {$safeAsunto}</p>
            <div style='background: #f9f9f9; padding: 15px; border-radius: 5px; margin-top: 10px;'>
                <strong>Mensaje:</strong><br/>
                {$safeMensaje}
            </div>
            <hr style='margin-top: 20px;' />
            <p style='font-size: 12px; color: #777;'>Mensaje enviado automáticamente desde el formulario de contacto web.</p>
        </div>
    ";

    $mail->AltBody = "Nuevo mensaje de contacto:\n\nNombre: {$nombre}\nEmail: {$email}\nTeléfono: " . ($phone ?: 'No proporcionado') . "\nC.P.: " . ($cp ?: 'No proporcionado') . "\nAsunto: {$asunto}\nMensaje:\n{$mensaje}";

    $mail->send();

    Response::json(true, '¡Mensaje enviado correctamente! Nos pondremos en contacto contigo pronto.');
} catch (Exception $e) {
    error_log('PHPMailer Error: ' . $e->getMessage() . ' | Info: ' . $mail->ErrorInfo);
    Response::error('No pudimos enviar tu mensaje en este momento. Por favor, inténtalo más tarde o escríbenos a contacto@asisve.org.', 500);
} catch (\Throwable $e) {
    error_log('Contact API Error: ' . $e->getMessage());
    Response::error('Error interno al procesar tu solicitud. Por favor, inténtalo de nuevo más tarde.', 500);
}
