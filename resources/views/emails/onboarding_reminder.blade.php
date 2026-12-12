<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Finish setting up your Mind Unite profile</title>
    <style>
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            background-color: #f4f7f9;
            margin: 0;
            padding: 0;
            -webkit-font-smoothing: antialiased;
        }

        .container {
            max-width: 600px;
            margin: 30px auto;
            background-color: #ffffff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.05);
        }

        .header {
            background-color: #043940;
            padding: 40px 20px;
            text-align: center;
        }

        .content {
            padding: 40px 35px;
            color: #334155;
            text-align: left;
            line-height: 1.6;
        }

        .content h2 {
            color: #043940;
            font-size: 22px;
            margin: 0 0 16px 0;
            font-weight: 700;
            letter-spacing: -0.3px;
        }

        .content p {
            font-size: 15px;
            color: #475569;
            margin-bottom: 20px;
        }

        /* --- Info Banner (same accent as the other account emails) --- */
        .info-box {
            background-color: #f8fafc;
            border-left: 4px solid #00c2cb;
            border-radius: 6px;
            padding: 14px 18px;
            margin: 25px 0;
            color: #1e293b;
            font-size: 14px;
            line-height: 1.5;
        }

        .steps {
            margin: 0;
            padding-left: 20px;
            color: #475569;
            font-size: 14px;
        }

        .steps li {
            margin-bottom: 6px;
        }

        .btn-container {
            margin: 28px 0;
            text-align: left;
        }

        .btn-login {
            background-color: #00c2cb;
            color: #ffffff !important;
            padding: 13px 26px;
            text-decoration: none;
            border-radius: 6px;
            font-weight: 600;
            font-size: 14px;
            display: inline-block;
            box-shadow: 0 4px 6px -1px rgba(4, 57, 64, 0.15);
        }

        .footer {
            background-color: #f9fafb;
            padding: 25px;
            text-align: center;
            font-size: 13px;
            color: #888888;
            border-top: 1px solid #eeeeee;
        }

        @media only screen and (max-width: 600px) {
            .responsive-logo {
                width: 300px !important;
                max-width: 300px !important;
            }

            .content {
                padding: 30px 20px;
            }
        }
    </style>
</head>

<body>
    <div class="container">
        <!-- Header -->
        <div class="header" style="text-align: center; padding: 20px;">
            <a href="https://mindunite.com" target="_blank" style="text-decoration: none;">
                <img src="{{ asset('assets/img/logo.png') }}" alt="Mind Unite Logo" class="responsive-logo"
                    style="width: 500px; max-width: 100%; height: auto; display: block; margin: 0 auto; border: 0;">
            </a>
        </div>

        <!-- Content -->
        <div class="content">
            <h2>Your profile is almost ready</h2>

            <p>Hi{!! $name !== '' ? ' <strong>'.e($name).'</strong>' : '' !!},</p>

            @if ($emailVerified)
                <p>You created a <strong>Mind Unite</strong> account but have not finished setting up your profile
                    yet. Until you do, colleagues, mentors and employers cannot find you on the network.</p>

                <!-- Info Box with Left Border Accent -->
                <div class="info-box">
                    It only takes a couple of minutes. Pick up where you left off:
                    <ul class="steps" style="margin-top: 8px;">
                        <li>Add your name, title and photo</li>
                        <li>Tell us your profession and field of study</li>
                        <li>Choose the topics you want to follow</li>
                    </ul>
                </div>
            @else
                <p>You started signing up for <strong>Mind Unite</strong> but have not confirmed your email address
                    yet, so your account is not active.</p>

                <!-- Info Box with Left Border Accent -->
                <div class="info-box">
                    Log in with the email and password you signed up with. We will send you a new confirmation code,
                    and you can finish setting up your profile right after.
                </div>
            @endif

            <!-- Primary Action CTA Button -->
            <div class="btn-container">
                <a href="{{ $actionUrl }}" class="btn-login">
                    {{ $emailVerified ? 'Finish My Profile' : 'Continue Sign-Up' }}
                </a>
            </div>

            <p style="font-size: 14px; color: #64748b;">If you did not create this account, you can safely ignore
                this email.</p>

            <p style="margin-top: 30px; margin-bottom: 0;">Best regards,<br>
                <strong>The Mind Unite Team</strong>
            </p>
        </div>

        <!-- Footer -->
        <div class="footer">
            &copy; {{ date('Y') }} <a href="https://mindunite.com" target="_blank"
                style="text-decoration: none; color: #00c2cb; font-weight: bold;">Mind Unite</a>. All rights
            reserved.<br>
            Psychology and Neuroscience Community.
        </div>
    </div>
</body>

</html>
