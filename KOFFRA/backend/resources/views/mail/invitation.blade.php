Bonjour,

@if ($role === 'collaborator')
{{ $inviterName }} vous invite à rejoindre KOFFRA comme collaborateur : vous disposerez
de votre propre espace sécurisé pour enregistrer vos contacts et accès.
@else
{{ $inviterName }} vous invite à devenir administrateur du coffre-fort KOFFRA.
@endif

Créer votre compte : {{ $acceptUrl }}

Ce lien est personnel, à usage unique, et expire dans {{ $ttlHours }} heures.

Important : avant d'activer votre accès, {{ $inviterName }} vous appellera
pour comparer l'empreinte de sécurité affichée sur votre écran. Ne validez rien
si vous n'attendiez pas cette invitation.
