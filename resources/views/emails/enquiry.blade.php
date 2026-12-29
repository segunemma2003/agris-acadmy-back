From: {!! $enquiry->name !!} <{!! $enquiry->email !!}>
Subject: {!! $enquiry->subject !!}

{!! $enquiry->message !!}

--
Reply to this email to answer them. It's also saved in the admin panel:
{!! \App\Support\Region::panelUrl('/admin/support-messages') !!}
