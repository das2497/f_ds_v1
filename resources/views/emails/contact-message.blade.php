<x-emails.layout>
    <h2 style="margin:0 0 8px;color:#111827;">{{ $topic }}</h2>
    <p style="color:#64748B;font-size:14px;">From {{ $name }} ({{ $email }}), sent from the contact page. Reply to this email to answer them.</p>
    @if ($orderNumber)
        <p style="color:#64748B;font-size:14px;">Order number: <strong>{{ $orderNumber }}</strong></p>
    @endif
    <p style="color:#111827;font-size:14px;line-height:1.6;margin:16px 0;">{!! nl2br(e($body)) !!}</p>
</x-emails.layout>
