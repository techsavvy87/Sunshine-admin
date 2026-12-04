<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #1f2937; max-width: 600px; margin: 0 auto; padding: 20px; background-color: #f9fafb;">
    <div style="background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px;">
        <p>Hello {{ $mailData['recipient_name'] ?: 'Facility Owner' }},</p>

        <div style="background-color: {{ $mailData['is_final'] ? '#fee2e2' : '#fef3c7' }}; border-left: 4px solid {{ $mailData['is_final'] ? '#dc2626' : '#d97706' }}; padding: 12px 16px; margin: 16px 0; border-radius: 4px;">
            <strong>{{ $mailData['is_final'] ? 'Final reminder:' : 'Payment reminder:' }}</strong> {{ $mailData['message'] }}
        </div>

        <div style="background-color: #f3f4f6; border-radius: 6px; padding: 12px 16px; margin: 16px 0;">
            <p style="margin: 6px 0;"><strong>Invoice:</strong> {{ $mailData['invoice_number'] }}</p>
            <p style="margin: 6px 0;"><strong>Billing period:</strong> {{ $mailData['billing_period'] }}</p>
            <p style="margin: 6px 0;"><strong>Amount:</strong> {{ $mailData['amount'] }}</p>
            <p style="margin: 6px 0;"><strong>Due date:</strong> {{ $mailData['due_date'] }}</p>
            <p style="margin: 6px 0;"><strong>Grace period ends:</strong> {{ $mailData['grace_ends'] }}</p>
        </div>

        <p>If the invoice is still unpaid after the grace period, access to the portal will be restricted until it is paid.</p>

        <p style="text-align: center; margin: 24px 0;">
            <a href="{{ $mailData['action_url'] }}" style="display: inline-block; padding: 12px 28px; border-radius: 6px; background-color: #2563eb; color: #ffffff; font-weight: bold; text-decoration: none;">{{ $mailData['action_label'] }}</a>
        </p>

        <div style="margin-top: 24px; color: #6b7280; font-size: 14px;">
            Best regards,<br>
            <strong>Sunshine Spot Team</strong>
        </div>
    </div>
</body>
</html>
