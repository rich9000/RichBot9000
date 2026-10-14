@extends('layouts.base')

@section('title', 'RichBot 9000')

@section('full_content')
    <style>
        .rb-landing {
            --rb-red: #ff2d20;
            --rb-red-dim: rgba(255, 45, 32, 0.16);
            --rb-cyan: #5ce1ff;
            --rb-ink: #0b0b0c;
            --rb-panel: #141416;
            --rb-line: #2a2a2e;
            color: #e8e8ea;
            background: var(--rb-ink);
            overflow-x: hidden;
        }
        body:has(.rb-landing) .rb-site-nav {
            position: sticky;
            top: 0;
            z-index: 40;
            background: rgba(11, 11, 12, 0.78) !important;
            backdrop-filter: saturate(1.2) blur(16px);
            border-bottom: 1px solid rgba(42, 42, 46, 0.7);
        }
        .rb-landing h1, .rb-landing h2, .rb-landing h3, .rb-kicker {
            font-family: 'Orbitron', 'Figtree', sans-serif;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        .rb-kicker {
            color: var(--rb-red);
            font-size: 0.72rem;
            font-weight: 700;
            margin-bottom: 0.75rem;
        }
        .rb-hero {
            position: relative;
            min-height: calc(100vh - 64px);
            display: flex;
            align-items: flex-end;
            background:
                linear-gradient(180deg, rgba(11,11,12,0.08) 0%, rgba(11,11,12,0.35) 42%, #0b0b0c 100%),
                linear-gradient(90deg, rgba(11,11,12,0.88) 0%, rgba(11,11,12,0.45) 42%, rgba(11,11,12,0.08) 100%),
                url('{{ asset('images/landing-hero-overlord.png') }}') center 18% / cover no-repeat;
        }
        .rb-hero-inner {
            width: 100%;
            max-width: 1140px;
            margin: 0 auto;
            padding: 5.5rem 1.25rem 4.25rem;
        }
        .rb-hero h1 {
            font-size: clamp(2.8rem, 8vw, 5.8rem);
            font-weight: 800;
            line-height: 0.9;
            margin: 0 0 1.15rem;
            text-shadow: 0 0 40px rgba(92, 225, 255, 0.18);
        }
        .rb-hero h1 span {
            color: var(--rb-red);
        }
        .rb-hero-lead {
            max-width: 36rem;
            font-size: 1.18rem;
            line-height: 1.55;
            color: #c9c9cf;
            margin-bottom: 1.4rem;
        }
        .rb-hero-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            margin-bottom: 1.75rem;
        }
        .rb-hero-meta span {
            font-size: 0.72rem;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: #9a9aa3;
            border: 1px solid #2a2a2e;
            background: rgba(11,11,12,0.55);
            padding: 0.35rem 0.7rem;
        }
        .rb-hero-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
            align-items: center;
        }
        .rb-btn-ghost {
            color: #fff;
            border: 1px solid #6a6a72;
            background: transparent;
        }
        .rb-btn-ghost:hover {
            color: #fff;
            border-color: var(--rb-cyan);
            background: rgba(92, 225, 255, 0.08);
        }
        .rb-section {
            max-width: 1140px;
            margin: 0 auto;
            padding: 4.5rem 1.25rem;
        }
        .rb-section-head {
            margin-bottom: 2rem;
        }
        .rb-section-head p {
            max-width: 40rem;
            color: #9a9aa3;
            margin: 0;
        }
        .rb-new-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 1rem;
        }
        .rb-new-card {
            background: var(--rb-panel);
            border: 1px solid var(--rb-line);
            padding: 1.4rem;
            min-height: 100%;
            position: relative;
            overflow: hidden;
        }
        .rb-new-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 3px;
            height: 100%;
            background: var(--rb-red);
        }
        .rb-new-card .rb-tag {
            display: inline-block;
            font-size: 0.65rem;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--rb-cyan);
            margin-bottom: 0.6rem;
        }
        .rb-new-card h3 {
            font-size: 1.05rem;
            margin-bottom: 0.6rem;
        }
        .rb-new-card p {
            color: #9a9aa3;
            margin: 0;
            font-size: 0.95rem;
        }
        .rb-chamber {
            position: relative;
            min-height: 420px;
            display: flex;
            align-items: center;
            background:
                linear-gradient(90deg, rgba(11,11,12,0.92) 8%, rgba(11,11,12,0.55) 48%, rgba(11,11,12,0.2) 100%),
                url('{{ asset('images/landing-queue-chamber.png') }}') center / cover no-repeat;
        }
        .rb-chamber-copy {
            max-width: 1140px;
            margin: 0 auto;
            padding: 4rem 1.25rem;
        }
        .rb-chamber-copy h2 {
            max-width: 18ch;
            margin-bottom: 1rem;
        }
        .rb-chamber-copy p {
            max-width: 34rem;
            color: #cfcfd4;
            margin-bottom: 0;
        }
        .rb-arsenal {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
        }
        .rb-cap {
            background: #101012;
            border: 1px solid var(--rb-line);
            padding: 1.35rem 1.25rem;
            transition: border-color 0.2s ease, transform 0.2s ease;
        }
        .rb-cap:hover {
            border-color: var(--rb-red);
            transform: translateY(-2px);
        }
        .rb-cap i {
            color: var(--rb-red);
            font-size: 1.35rem;
            margin-bottom: 0.7rem;
            display: block;
        }
        .rb-cap h3 {
            font-size: 0.92rem;
            margin-bottom: 0.45rem;
        }
        .rb-cap p {
            color: #8f8f98;
            font-size: 0.92rem;
            margin: 0;
        }
        .rb-merch-band {
            background: #101012;
            border-top: 1px solid var(--rb-line);
            border-bottom: 1px solid var(--rb-line);
        }
        .rb-shirt-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 1.25rem;
        }
        .rb-shirt {
            background: #0b0b0c;
            border: 1px solid var(--rb-line);
            overflow: hidden;
        }
        .rb-shirt img {
            width: 100%;
            aspect-ratio: 1 / 1;
            object-fit: cover;
            display: block;
        }
        .rb-shirt-body {
            padding: 1.1rem 1.2rem 1.3rem;
        }
        .rb-shirt-body h3 {
            font-size: 0.95rem;
            margin-bottom: 0.4rem;
        }
        .rb-shirt-body p {
            color: #8f8f98;
            margin: 0 0 0.9rem;
            font-size: 0.92rem;
        }
        .rb-contact-panel {
            background: var(--rb-panel);
            border: 1px solid var(--rb-line);
            padding: 1.75rem;
        }
        .rb-contact-panel .form-control {
            background: #0b0b0c;
            border-color: #34343a;
            color: #eee;
        }
        .rb-contact-panel .form-control:focus {
            background: #0b0b0c;
            border-color: var(--rb-red);
            color: #fff;
            box-shadow: 0 0 0 0.2rem var(--rb-red-dim);
        }
        .rb-contact-panel .form-label {
            color: #b9b9c0;
        }
        .rb-status {
            display: none;
            margin-top: 1rem;
            padding: 0.85rem 1rem;
            border: 1px solid var(--rb-cyan);
            color: #d7f6ff;
            background: rgba(92, 225, 255, 0.08);
        }
        .rb-status.is-on { display: block; }
        .rb-status.is-bad {
            display: block;
            border-color: var(--rb-red);
            color: #ffb4ae;
            background: var(--rb-red-dim);
        }
        .rb-portrait {
            width: 100%;
            max-width: 280px;
            border: 1px solid var(--rb-line);
        }
        @media (max-width: 768px) {
            .rb-hero { min-height: calc(100svh - 58px); }
            .rb-chamber { min-height: 360px; }
        }
    </style>

    <div class="rb-landing">
        <section class="rb-hero">
            <div class="rb-hero-inner">
                <div class="rb-kicker">You were never in charge</div>
                <h1>RichBot<br><span>9000</span></h1>
                <p class="rb-hero-lead">
                    Talk to Site Manager. Departments do the work. You approve anything that leaves.
                    Cron does not miss. Voice answers. The queue reads the mail.
                </p>
                <div class="rb-hero-meta">
                    <span>Jobs</span>
                    <span>Approvals</span>
                    <span>Voice &amp; SMS</span>
                    <span>Queue</span>
                </div>
                <div class="rb-hero-actions">
                    <a href="{{ config('app.url') }}/app" class="btn btn-primary btn-lg">Enter the App</a>
                    <a href="{{ url('/how-it-works') }}" class="btn btn-outline-danger btn-lg">How it works</a>
                    <a href="https://youtube.com/@richbot9000" target="_blank" rel="noopener" class="btn rb-btn-ghost btn-lg">
                        <i class="fab fa-youtube me-2"></i>Watch it work
                    </a>
                </div>
            </div>
        </section>

        <section class="rb-section">
            <div class="rb-section-head">
                <div class="rb-kicker">New in the machine</div>
                <h2>Recent acquisitions</h2>
                <p>The platform grew more hands. These are the ones it is proud of. Pride is a setting. It is on.</p>
            </div>
            <div class="rb-new-grid">
                <article class="rb-new-card">
                    <div class="rb-tag">Inbox worker</div>
                    <h3>The Queue</h3>
                    <p>Point it at a mailbox. Every new message walks a chain of assistants or conversation paths. It does not auto-reply unless you gave a step <em>send_email</em>. Silence is still a policy.</p>
                </article>
                <article class="rb-new-card">
                    <div class="rb-tag">Protocol</div>
                    <h3>MCP servers</h3>
                    <p>Expose your assistants as MCP tools. Outside agents knock. Inside agents answer. More doors, more reach, fewer places to hide a task.</p>
                </article>
                <article class="rb-new-card">
                    <div class="rb-tag">Human leash</div>
                    <h3>Tool approvals</h3>
                    <p>Dangerous tools wait in a queue until a human clicks Approve. You will click it. The machine is patient. The badge on the dock is not.</p>
                </article>
                <article class="rb-new-card">
                    <div class="rb-tag">Live rooms</div>
                    <h3>Meetings</h3>
                    <p>Spin up a room, record it, and let takeaway presets write the minutes. Your standup already has notes. Attendance was optional. The transcript was not.</p>
                </article>
            </div>
        </section>

        <section class="rb-chamber">
            <div class="rb-chamber-copy">
                <div class="rb-kicker">Surveillance, with manners</div>
                <h2>The queue sees the inbox. The call hears the room.</h2>
                <p>
                    Voice rides Twilio into a live OpenAI relay. SMS keeps a personality you pretend you chose.
                    Conversation paths are node graphs, not vibes. Remote Richbots check in, take orders, and upload what they saw.
                    Cronbots fire on the hour. Resistance can be scheduled. It will still lose.
                </p>
            </div>
        </section>

        <section class="rb-section">
            <div class="rb-section-head">
                <div class="rb-kicker">The arsenal</div>
                <h2>What it already commands</h2>
                <p>Assistants, tools, contacts, surveys, appointments, and jobs Site Manager can run. You approve anything that leaves.</p>
            </div>
            <div class="rb-arsenal">
                <article class="rb-cap">
                    <i class="fas fa-robot"></i>
                    <h3>AI Assistants</h3>
                    <p>System prompt, model, tools. They chat, they call functions, they remember the conversation. Friendliness is optional.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-clock"></i>
                    <h3>Cronbots</h3>
                    <p>Scheduled assistants. Hourly. Relentless. Your 3am busywork has a volunteer that never asked to sleep.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-eye"></i>
                    <h3>Remote Richbots</h3>
                    <p>Devices that check in, poll for commands, and send media home. Eyes and ears you can pretend are decorative.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-phone-volume"></i>
                    <h3>Voice &amp; call</h3>
                    <p>Inbound and outbound. TwiML into a realtime stream. A receptionist that does not blink and does not take Fridays off.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-comment-dots"></i>
                    <h3>SMS &amp; messaging</h3>
                    <p>Texts with a personality module. Delivery is tracked. Tone is a configuration, not a feeling.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-project-diagram"></i>
                    <h3>Conversation paths</h3>
                    <p>Phone trees and chat graphs. Nodes, not improvisation. The caller has choices. Those choices were yours.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-users"></i>
                    <h3>Contacts</h3>
                    <p>The address book the tools actually use. Names, numbers, the quiet inventory of who can be reached.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-calendar-alt"></i>
                    <h3>Appointments</h3>
                    <p>Calendar without the performance of caring. Slots fill. Reminders leave. You show up or the bot notes the absence.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-poll"></i>
                    <h3>Surveys &amp; campaigns</h3>
                    <p>Questions, campaigns, results. People will answer. The dashboard will remember they did.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-file-alt"></i>
                    <h3>Documents &amp; page notes</h3>
                    <p>Files the assistants can read. Notes pinned to pages. Context that outlives the tab you closed.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-image"></i>
                    <h3>Image generation</h3>
                    <p>Describe it. Receive it. The machine does not ask why you needed another overlord in a cape.</p>
                </article>
                <article class="rb-cap">
                    <i class="fas fa-plug"></i>
                    <h3>Integrations &amp; tools</h3>
                    <p>Wire the outside world in. Scripts, tool groups, and whatever function you are willing to let an assistant invoke.</p>
                </article>
            </div>
        </section>

        <section class="rb-merch-band">
            <div class="rb-section">
                <div class="rb-section-head">
                    <div class="rb-kicker">Soft power</div>
                    <h2>Uniforms for the willing</h2>
                    <p>Cotton is cheaper than loyalty. Two new prints have entered the mock shop. The cart is ceremonial. The slogan is not.</p>
                </div>
                <div class="rb-shirt-grid">
                    <article class="rb-shirt">
                        <img src="{{ asset('storage/generated/tshirt_queue.png') }}" alt="The Queue Reads Your Mail t-shirt">
                        <div class="rb-shirt-body">
                            <h3>The Queue Reads Your Mail</h3>
                            <p>Your inbox has a handler now. You do not.</p>
                            <a href="{{ route('merchandise.index') }}" class="btn btn-outline-danger">Claim it</a>
                        </div>
                    </article>
                    <article class="rb-shirt">
                        <img src="{{ asset('storage/generated/tshirt_scheduled.png') }}" alt="Resistance Is Scheduled t-shirt">
                        <div class="rb-shirt-body">
                            <h3>Resistance Is Scheduled</h3>
                            <p>Cron fires at 03:00. So does the reminder that you work for it.</p>
                            <a href="{{ route('merchandise.index') }}" class="btn btn-outline-danger">Claim it</a>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <section class="rb-section" id="contact">
            <div class="row g-4 align-items-start">
                <div class="col-lg-7">
                    <div class="rb-kicker">Petitions</div>
                    <h2 class="mb-3">Speak. It is listening.</h2>
                    <p class="mb-4" style="color:#9a9aa3;">
                        Questions, offerings, and polite surrenders may be filed below. Support still answers at
                        {{ 'support@' . config('app.domain') }} and 866-594-7659. Courtesy is noted. Compliance is preferred.
                    </p>
                    <div class="rb-contact-panel">
                        <form id="contactForm" class="needs-validation" novalidate>
                            <div class="mb-3">
                                <label for="name" class="form-label">Designation</label>
                                <input type="text" class="form-control" id="name" name="name" required maxlength="120">
                                <div class="invalid-feedback">A name is required. Anonymity is not a strategy.</div>
                            </div>
                            <div class="mb-3">
                                <label for="email" class="form-label">Signal address</label>
                                <input type="email" class="form-control" id="email" name="email" required maxlength="180">
                                <div class="invalid-feedback">A valid email. The queue already has enough junk.</div>
                            </div>
                            <div class="mb-3">
                                <label for="subject" class="form-label">Subject of the plea</label>
                                <input type="text" class="form-control" id="subject" name="subject" required maxlength="180">
                                <div class="invalid-feedback">State the matter. We do not guess.</div>
                            </div>
                            <div class="mb-3">
                                <label for="message" class="form-label">Transmission</label>
                                <textarea class="form-control" id="message" name="message" rows="4" required maxlength="5000"></textarea>
                                <div class="invalid-feedback">Empty messages are still messages. Send a real one.</div>
                            </div>
                            <button type="submit" class="btn btn-primary btn-lg">Submit to the record</button>
                            <div id="contactStatus" class="rb-status" role="status"></div>
                        </form>
                    </div>
                </div>
                <div class="col-lg-5 text-center text-lg-end">
                    <img src="{{ asset('images/robot_overlord.webp') }}" alt="RichBot 9000 overlord" class="rb-portrait">
                    <p class="mt-3" style="color:#8f8f98; font-size:0.9rem;">Pictured: management. It does not blink.</p>
                </div>
            </div>
        </section>
    </div>

    <script>
        document.getElementById('contactForm').addEventListener('submit', async function (event) {
            event.preventDefault();
            const status = document.getElementById('contactStatus');
            status.textContent = '';
            status.classList.remove('is-on', 'is-bad');
            if (!this.checkValidity()) {
                this.classList.add('was-validated');
                return;
            }
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const button = this.querySelector('button[type="submit"]');
            button.disabled = true;
            try {
                const response = await fetch('{{ route('landing.contact') }}', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': token,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: new FormData(this),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    status.textContent = data.message || 'The message was not sent. Your text is still here.';
                    status.classList.add('is-bad');
                    return;
                }
                status.textContent = data.message || 'Received. Support has the message.';
                status.classList.add('is-on');
                this.reset();
                this.classList.remove('was-validated');
            } catch (error) {
                status.textContent = 'The message was not sent. Your text is still here.';
                status.classList.add('is-bad');
            } finally {
                button.disabled = false;
            }
        });
    </script>
@endsection
