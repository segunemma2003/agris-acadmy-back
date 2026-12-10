<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $course->title }} - Agrisiti Academy</title>
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px; background-color: #f4f4f4; }
        .container { background-color: #ffffff; border-radius: 10px; padding: 30px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .header { text-align: center; background: linear-gradient(135deg, #3E6866 0%, #50C1AE 100%); color: white; padding: 30px; border-radius: 10px 10px 0 0; margin: -30px -30px 30px -30px; }
        .header h1 { margin: 0; font-size: 22px; }
        .course-box { background-color: #f8f9fa; border-left: 4px solid #50C1AE; padding: 20px; margin: 20px 0; border-radius: 4px; }
        .course-box h2 { margin: 0 0 8px 0; color: #3E6866; font-size: 20px; }
        .note { white-space: pre-line; }
        .button { display: inline-block; background: #3E6866; color: #ffffff !important; text-decoration: none; padding: 12px 28px; border-radius: 6px; font-weight: bold; }
        .footer { text-align: center; color: #888; font-size: 12px; margin-top: 30px; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>A new course for you on Agrisiti Academy</h1>
        </div>

        <p>Hello {{ $user->first_name ?: \Illuminate\Support\Str::before($user->name, ' ') ?: 'there' }},</p>

        @if ($note)
            <p class="note">{{ $note }}</p>
        @endif

        <div class="course-box">
            <h2>{{ $course->title }}</h2>
            @if ($course->short_description)
                <p>{{ $course->short_description }}</p>
            @endif
        </div>

        <p style="text-align: center;">
            <a href="{{ $url }}" class="button">View the course</a>
        </p>

        <p style="font-size: 13px; color: #666;">If the button doesn't work, copy this link into your browser:<br>{{ $url }}</p>

        <div class="footer">
            <p>Agrisiti Academy · You're receiving this because you have an Agrisiti Academy account.</p>
        </div>
    </div>
</body>
</html>
