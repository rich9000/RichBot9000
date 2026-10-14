@extends('legal.document')

@section('title', 'Terms of Service | RichBot 9000')

@section('legal')
    <h1>Terms of Service</h1>
    <p class="rb-legal-meta">
        Effective date: September 1, 2026<br>
        Last updated: September 1, 2026
    </p>

    <p>
        These Terms of Service (“Terms”) govern access to and use of RichBot9000 products at
        <a href="{{ url('/') }}">richbot9000.com</a>, including the web app, APIs, voice and SMS programs, meetings,
        merchandise, and related services (the “Services”). By creating an account, visiting the site, or using the
        Services, you agree to these Terms and our <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.
    </p>
    <p>
        If you use the Services on behalf of an organization, you represent that you have authority to bind that
        organization, and “you” includes that organization.
    </p>

    <h2>1. The Services</h2>
    <p>
        RichBot 9000 is an operations platform for AI assistants, tools, scheduled bots, contacts, surveys,
        appointments, projects, voice calls, SMS, meetings, files, and related automation. Features may change,
        and some features may be limited by role, plan, or third-party provider availability.
    </p>

    <h2>2. Accounts</h2>
    <ul>
        <li>You must provide accurate registration information, including a valid email address and phone number where requested.</li>
        <li>You are responsible for your credentials, API tokens, and activity under your account.</li>
        <li>You must be at least 13 years old, and old enough to form a binding contract where you live.</li>
        <li>We may require email and SMS verification before full access is granted.</li>
    </ul>

    <h2>3. Acceptable use</h2>
    <p>You may not use the Services to:</p>
    <ul>
        <li>Violate law, including privacy, recording-consent, TCPA, CAN-SPAM, or export rules.</li>
        <li>Send spam, phishing, or unsolicited marketing SMS, email, or calls.</li>
        <li>Contact people without a lawful basis and any required prior consent.</li>
        <li>Attempt unauthorized access, disrupt the Services, or probe systems you do not own.</li>
        <li>Upload malware, infringe intellectual property, or impersonate others.</li>
        <li>Use AI, voice, or messaging features to deceive, harass, or cause harm.</li>
        <li>Resell or scrape the Services except as we expressly allow.</li>
    </ul>
    <p>We may suspend or terminate access for suspected abuse, legal risk, or non-payment.</p>

    <h2>4. AI, voice, and automation</h2>
    <p>
        Assistants, phone trees, cronbots, and related tools generate output from models and workflows that can be
        incomplete, incorrect, or unexpected. You remain responsible for reviewing outputs before you rely on them,
        and for any actions the Services take using credentials, tools, or integrations you enable.
    </p>
    <p>
        Calls and meetings may be recorded, streamed, or transcribed as part of the product. You must obtain any
        notices and consents required for recording or automated calling in the jurisdictions of all participants.
    </p>

    <h2>5. SMS and messaging program</h2>
    <div class="rb-legal-callout">
        <p class="mb-2"><strong>Program:</strong> RichBot 9000 informational and account messages (verification, alerts, and other notices you request).</p>
        <p class="mb-2"><strong>Frequency:</strong> varies based on your use and opt-in.</p>
        <p class="mb-2"><strong>Rates:</strong> message and data rates may apply.</p>
        <p class="mb-0"><strong>Opt out:</strong> reply STOP to cancel. Reply HELP for help. Carriers are not liable for delayed or undelivered messages.</p>
    </div>
    <p>
        You may only send messages to recipients who have consented through a lawful opt-in. You must honor STOP,
        HELP, and similar commands. Consent for text messaging is not transferred to unaffiliated third parties for
        their own marketing. Details are in the <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.
        Opt-in is also available at <a href="{{ url('/notifications') }}">/notifications</a>.
    </p>

    <h2>6. Your content and licenses</h2>
    <p>
        You retain rights to content you submit (“User Content”). You grant us a worldwide, non-exclusive license to
        host, process, transmit, and display User Content solely to operate, secure, and improve the Services, and
        to provide features you enable (including sending content to model and telephony providers).
    </p>
    <p>You represent that you have all rights needed to submit User Content and to contact the people whose data you upload.</p>

    <h2>7. Third-party services</h2>
    <p>
        The Services may call Twilio, OpenAI, Ollama, Stripe, email providers, MCP servers, and other third parties
        you configure. Those services are governed by their own terms. We are not responsible for third-party outages,
        model behavior, or data handling beyond our instructions to those providers.
    </p>

    <h2>8. Merchandise and payments</h2>
    <p>
        Merchandise purchases are processed by Stripe. Prices, shipping, and availability may change. Except where
        law requires otherwise, sales are final once fulfilled. Contact
        <a href="mailto:support@richbot9000.com">support@richbot9000.com</a> for order issues.
    </p>

    <h2>9. Intellectual property</h2>
    <p>
        The Services, branding, software, and documentation are owned by RichBot9000 or its licensors. These Terms
        do not grant you any right to copy, modify, or reverse engineer the platform except as allowed by law.
    </p>

    <h2>10. Disclaimer of warranties</h2>
    <p>
        THE SERVICES ARE PROVIDED “AS IS” AND “AS AVAILABLE.” TO THE MAXIMUM EXTENT PERMITTED BY LAW, WE DISCLAIM
        ALL WARRANTIES, EXPRESS OR IMPLIED, INCLUDING MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE, AND
        NON-INFRINGEMENT. WE DO NOT WARRANT THAT THE SERVICES WILL BE UNINTERRUPTED, ERROR-FREE, OR THAT AI OUTPUT
        WILL BE ACCURATE.
    </p>

    <h2>11. Limitation of liability</h2>
    <p>
        TO THE MAXIMUM EXTENT PERMITTED BY LAW, RICHBOT9000 AND ITS SUPPLIERS WILL NOT BE LIABLE FOR INDIRECT,
        INCIDENTAL, SPECIAL, CONSEQUENTIAL, OR PUNITIVE DAMAGES, OR FOR LOST PROFITS, DATA, OR GOODWILL. OUR TOTAL
        LIABILITY FOR ANY CLAIM RELATING TO THE SERVICES WILL NOT EXCEED THE GREATER OF ONE HUNDRED U.S. DOLLARS
        ($100) OR THE AMOUNTS YOU PAID US FOR THE SERVICES IN THE THREE MONTHS BEFORE THE CLAIM.
    </p>

    <h2>12. Indemnification</h2>
    <p>
        You will defend and indemnify RichBot9000 against claims arising from your User Content, your communications
        (including SMS, email, and calls), your use of integrations, or your violation of these Terms or applicable law.
    </p>

    <h2>13. Termination</h2>
    <p>
        You may stop using the Services at any time. We may suspend or end access if you breach these Terms or if we
        discontinue a product. Sections that by their nature should survive (including 6, 9–12, 14, and 15) will survive.
    </p>

    <h2>14. Changes</h2>
    <p>
        We may update these Terms by posting a new version at this URL. If a change is material, we will update the
        date above. Continued use after the effective date constitutes acceptance.
    </p>

    <h2>15. Governing law</h2>
    <p>
        These Terms are governed by the laws of the State of Missouri, excluding conflict-of-law rules. Courts located
        in Jackson County, Missouri will have exclusive jurisdiction, except that we may seek injunctive relief in any
        forum. If a provision is unenforceable, the rest remains in effect.
    </p>

    <h2>16. Contact</h2>
    <p>
        RichBot9000<br>
        Email: <a href="mailto:support@richbot9000.com">support@richbot9000.com</a><br>
        Phone: 866-594-7659<br>
        Web: <a href="{{ url('/') }}">https://richbot9000.com</a>
    </p>
@endsection
