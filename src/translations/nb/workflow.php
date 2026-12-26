<?php

return [
  //
  // Email Messages
  //
  'workflow_publisher_notification_heading' => 'Når en skribent sender et utkast til godkjenning:',
  'workflow_publisher_notification_subject' => '"{{ submission.ownerTitle }}" har blitt sendt inn for godkjenning på {{ submission.ownerSite.name }}.',
  'workflow_publisher_notification_body' => "Hei {{ user.friendlyName }},\n\n" .
      "{{ review.user.name }} har sendt utkastet \"{{ submission.ownerTitle }}\" til godkjenning på {{ submission.ownerSite.name }}.\n\n" .
      "{% if review.notes %}Merknad: \"{{ review.notes|raw }}\"\n\n{% endif %}" .
      "For å gå gjennom det, vennligst logg inn i kontrollpanelet.\n\n" .
      "{{ submission.ownerCpUrl|raw }}",

  'workflow_editor_review_notification_heading' => 'Når en kontrollør godkjenner eller avslår et utkast fra en skribent:',
  'workflow_editor_review_notification_subject' => 'Ditt utkast til "{{ submission.ownerTitle }}" har blitt {{ review.status }} på {{ submission.ownerSite.name }}.',
  'workflow_editor_review_notification_body' => "Hei {{ user.friendlyName }},\n\n" .
      "Ditt utkast til {{ submission.ownerTitle }} har blitt {{ review.status }} {{ review.dateCreated | date }} på {{ submission.ownerSite.name }}.\n\n" .
      "{% if review.notes %}Merknad: \"{{ review.notes|raw }}\"\n\n{% endif %}" .
      "Se ditt utkast ved å logge inn i kontrollpanelet.\n\n" .
      "{{ submission.ownerCpUrl|raw }}",

  'workflow_editor_notification_heading' => 'Når en redaktør godkjenner eller avslår et utkast fra en skribent:',
  'workflow_editor_notification_subject' => 'Ditt utkast til "{{ submission.ownerTitle }}" har blitt {{ review.status }} på {{ submission.ownerSite.name }}.',
  'workflow_editor_notification_body' => "Hei {{ user.friendlyName }},\n\n" .
      "Ditt utkast til {{ submission.ownerTitle }} har blitt {{ review.status }} {{ review.dateCreated | date }} på {{ submission.ownerSite.name }}.\n\n" .
      "{% if review.notes %}Merknad: \"{{ review.notes|raw }}\"\n\n{% endif %}" .
      "Se ditt utkast ved å logge inn i kontrollpanelet.\n\n" .
      "{{ submission.ownerCpUrl|raw }}",
];
