<?php
// Sending emails with PHPMailer (https://github.com/PHPMailer/PHPMailer)

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';
require_once __DIR__ . '/config.php';

// ---------------------------------------------------------------------------
// Sending
// ---------------------------------------------------------------------------

// Send an email via the Gmail account of the park.
// Returns true when the email is sent, false when it failed.
function sendMail(string $email, string $name, string $subject, string $html, string $text): bool
{
    $mail = new PHPMailer(true); // true = throw an exception when something goes wrong

    try {
        // connection with the Gmail server
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->Port       = MAIL_PORT;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Timeout    = 10; // don't let the customer wait long when the mail server can't be reached
        $mail->CharSet    = 'UTF-8';

        // sender and receiver
        $mail->setFrom(MAIL_FROM, MAIL_NAME);
        $mail->addAddress($email, $name);

        // content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $text; // for mail programs that don't show HTML

        $mail->send();
        return true;
    } catch (Exception $exception) {
        // the reservation is saved anyway, only write the error to the PHP error log
        error_log('Bevestigingsmail niet verstuurd: ' . $mail->ErrorInfo);
        return false;
    }
}

// Send a confirmation to the customer right after booking.
// $booking needs: email, name, house, period, total, reservation_number
function sendBookingConfirmation(array $booking): bool
{
    return sendMail(
        $booking['email'],
        $booking['name'],
        'Bevestiging van uw reservering bij vakantiepark Waterland ' . $booking['reservation_number'],
        createConfirmationHtml($booking),
        createConfirmationText($booking)
    );
}

// Send a confirmation to a house owner who reserved the own house.
// $stay needs: email, name, house, period, cleaning, reservation_number
function sendOwnerStayConfirmation(array $stay): bool
{
    return sendMail(
        $stay['email'],
        $stay['name'],
        'Bevestiging van uw verblijf bij vakantiepark Waterland ' . $stay['reservation_number'],
        createOwnerStayHtml($stay),
        createOwnerStayText($stay)
    );
}

// ---------------------------------------------------------------------------
// Layout (styles are inline, because many mail programs ignore <style>)
// ---------------------------------------------------------------------------

// the frame of every email: blue header, content, footer
function mailLayout(string $content): string
{
    return '
    <div style="max-width: 560px; margin: 0 auto; font-family: Helvetica, Arial, sans-serif; color: #222;">
        <div style="padding: 20px 24px; background: #1b4a66; color: #fff; font-size: 20px; font-weight: bold;">
            Vakantiepark Waterland
        </div>
        <div style="padding: 24px; border: 1px solid #e4eef4; border-top: none;">' . $content . '</div>
        <p style="margin: 12px 0 0; font-size: 12px; color: #888; text-align: center;">Wijmenga-Kramer 2026&copy;</p>
    </div>';
}

// one row of the overview table
function mailRow(string $label, string $value, bool $bold = false): string
{
    return '
                <tr>
                    <td style="padding: 8px 0; color: #555; border-top: 1px solid #e4eef4;">' . $label . '</td>
                    <td style="padding: 8px 0; text-align: right; border-top: 1px solid #e4eef4;' . ($bold ? ' font-weight: bold;' : '') . '">' . htmlspecialchars($value) . '</td>
                </tr>';
}

// the last row of the overview table: the amount to pay
function mailTotalRow(string $label, string $value): string
{
    return '
                <tr>
                    <td style="padding: 12px 0 0; font-size: 18px; font-weight: bold; border-top: 2px solid #1b4a66;">' . $label . '</td>
                    <td style="padding: 12px 0 0; font-size: 18px; font-weight: bold; text-align: right; border-top: 2px solid #1b4a66; color: #1b4a66;">' . htmlspecialchars($value) . '</td>
                </tr>';
}

// ---------------------------------------------------------------------------
// Email for a guest
// ---------------------------------------------------------------------------

function createConfirmationHtml(array $booking): string
{
    return mailLayout('
            <p style="margin: 0 0 16px;">Beste ' . htmlspecialchars($booking['name']) . ',</p>
            <p style="margin: 0 0 20px;">Bedankt voor uw reservering! We hebben hem goed ontvangen en kijken uit naar uw verblijf. Hieronder vindt u een kort overzicht van uw verblijf.</p>

            <table style="width: 100%; border-collapse: collapse; margin-bottom: 20px;">'
                . mailRow('Reserveringsnummer', $booking['reservation_number'], true)
                . mailRow('Huisje', $booking['house'])
                . mailRow('Periode', $booking['period'])
                . mailTotalRow('Totaalbedrag', $booking['total']) . '
            </table>

            <p style="margin: 0 0 16px;">U kunt inchecken vanaf 14:00 uur, op de dag van vertrek verwachten we u om 10:00 uur uit te checken.</p>
            <p style="margin: 0;">We wensen u alvast een fijne vakantie!<br>Met de vriendelijke groeten van team Waterland,<br>Vakantiepark Waterland</p>');
}

function createConfirmationText(array $booking): string
{
    return "Beste {$booking['name']},\n\n"
        . "Bedankt voor uw reservering! We hebben hem goed ontvangen en kijken uit naar uw verblijf. Hieronder vindt u een kort overzicht van uw verblijf.\n\n"
        . "Reserveringsnummer: {$booking['reservation_number']}\n"
        . "Huisje: {$booking['house']}\n"
        . "Periode: {$booking['period']}\n"
        . "Totaalbedrag: {$booking['total']}\n\n"
        . "U kunt inchecken vanaf 14:00 uur, op de dag van vertrek verwachten we u om 10:00 uur uit te checken.\n\n"
        . "We wensen u alvast een fijne vakantie!\n\n"
        . "Met de vriendelijke groeten van team Waterland,\n"
        . "Vakantiepark Waterland";
}

// ---------------------------------------------------------------------------
// Email for a house owner (own stay: no rent, only cleaning costs)
// ---------------------------------------------------------------------------

function createOwnerStayHtml(array $stay): string
{
    return mailLayout('
            <p style="margin: 0 0 16px;">Beste ' . htmlspecialchars($stay['name']) . ',</p>
            <p style="margin: 0 0 20px;">Uw eigen verblijf in uw huisje is vastgelegd. In deze periode wordt uw huisje niet aan gasten verhuurd. Hieronder vindt u een overzicht over uw verblijf.</p>

            <table style="width: 100%; border-collapse: collapse; margin-bottom: 20px;">'
                . mailRow('Reserveringsnummer', $stay['reservation_number'], true)
                . mailRow('Huisje', $stay['house'])
                . mailRow('Periode', $stay['period'])
                . mailRow('Huur', 'geen (eigen huisje)')
                . mailTotalRow('Schoonmaakkosten', $stay['cleaning']) . '
            </table>

            <p style="margin: 0;">We wensen u een fijn verblijf namens team Waterland!</p>');
}

function createOwnerStayText(array $stay): string
{
    return "Beste {$stay['name']},\n\n"
        . "Uw eigen verblijf in uw huisje is vastgelegd. In deze periode wordt uw huisje niet aan gasten verhuurd. Hieronder vindt u een overzicht over uw verblijf.\n\n"
        . "Reserveringsnummer: {$stay['reservation_number']}\n"
        . "Huisje: {$stay['house']}\n"
        . "Periode: {$stay['period']}\n"
        . "Huur: geen (eigen huisje)\n"
        . "Schoonmaakkosten: {$stay['cleaning']}\n\n"
        . "We wensen u een fijn verblijf namens team Waterland!";
}
