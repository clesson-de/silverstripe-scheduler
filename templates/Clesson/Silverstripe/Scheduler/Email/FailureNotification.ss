<%-- Email about a failed or automatically disabled job (FailureNotificationService). Websites can replace this template. --%>
<p>$Intro</p>
<p><strong>$JobTitle</strong> — $StatusLabel</p>
<% if $Message %><pre style="white-space:pre-wrap">$Message</pre><% end_if %>
<p>$Outro</p>
