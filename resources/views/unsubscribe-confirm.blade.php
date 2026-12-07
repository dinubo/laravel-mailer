<form method="POST" action="{{ route('mailer.unsubscribe.store', $message->refId()) }}">
    <p>Unsubscribe from these emails?</p>
    <button type="submit">Unsubscribe</button>
</form>
