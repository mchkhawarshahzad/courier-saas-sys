<?php

namespace App\Modules\Website;

/** First words for every standard page. {company}, {city}, {phone} and {email} are filled in when the page is shown. */
class StarterContent
{
    /** @return array<string, array<string, mixed>> */
    public static function pages(): array
    {
        $section = fn (string $type, array $content) => ['type' => $type, 'is_visible' => true, 'content' => $content];
        $text = fn (string $body, ?string $heading = null) => $section('text', ['heading' => $heading, 'body' => $body]);
        $item = fn (string $title, string $words, ?string $icon = null, ?string $link = null) => array_filter(['icon' => $icon, 'title' => $title, 'text' => $words, 'link' => $link]);
        $cta = fn (string $heading, string $words, string $button, string $link) => $section('cta', ['heading' => $heading, 'text' => $words, 'button' => $button, 'link' => $link]);
        $services = [
            $item('Domestic shipping', 'Between any two addresses in the cities we serve, with a choice of speed.', 'truck', 'page:domestic'),
            $item('International shipping', 'Parcels and documents to other countries, with help on the paperwork.', 'globe2', 'page:international'),
            $item('Cash on delivery', 'We collect the money at the door and keep a record of every payment.', 'cash-coin', 'page:cod'),
            $item('E-commerce shipping', 'Import your orders, print labels and follow every parcel in one place.', 'cart3', 'page:ecommerce'),
        ];

        return [
            'home' => [
                'seo_title' => 'Courier and parcel delivery', 'description' => 'Track a parcel, get a price and book a courier online with {company}.',
                'sections' => [
                    $section('hero', ['heading' => 'Your parcel, from door to door', 'text' => 'Book a pickup, see the price before you send, and follow every step until it is delivered.']),
                    $section('banners', []),
                    $section('services', ['heading' => 'What we carry for you', 'text' => 'One courier for a single letter, a shop full of orders, or a delivery abroad.', 'items' => $services]),
                    $section('steps', ['heading' => 'Sending takes three steps', 'items' => [
                        $item('Get the price', 'Enter where it goes and what it weighs. You see the full price, with surcharges and tax.'),
                        $item('Book it', 'Fill in both addresses and choose a pickup day, or bring the parcel to a branch.'),
                        $item('Follow it', 'Your tracking number works from the moment you book. No account needed.'),
                    ]]),
                    $section('coverage', ['heading' => 'Where we deliver', 'text' => 'We collect and deliver in these cities. Not on the list? Ask us, we may have a partner there.']),
                    $section('stats', ['heading' => '{company} in figures', 'items' => [
                        ['source' => 'delivered', 'label' => 'parcels delivered'], ['source' => 'cities', 'label' => 'cities served'], ['source' => 'branches', 'label' => 'branches'], ['source' => 'on_time', 'label' => 'delivered on time'],
                    ]]),
                    $section('testimonials', ['heading' => 'What customers say']),
                    $cta('Sending parcels every day?', 'Open a merchant account to book in bulk, save addresses and print your own labels.', 'Open a merchant account', 'page:merchants'),
                    $section('contact', ['heading' => 'Talk to us']),
                ],
            ],
            'about' => [
                'description' => 'Who {company} is and how we work.', 'intro' => 'A courier company from {city}.', 'starter' => true,
                'sections' => [
                    $text('<p>{company} collects, transports and delivers parcels and documents. Our branches, couriers and customer service work from one system, so whoever you ask sees the same information about your parcel.</p><p>We think a courier should be easy to check. That is why prices are calculated in front of you and every handover is recorded.</p>', 'What we do'),
                    $section('stats', ['heading' => null, 'items' => [['source' => 'branches', 'label' => 'branches'], ['source' => 'cities', 'label' => 'cities served'], ['source' => 'delivered', 'label' => 'parcels delivered']]]),
                    $section('contact', ['heading' => 'Visit or call us']),
                ],
            ],
            'services' => [
                'description' => 'Domestic and international delivery, cash on delivery and shipping for online shops.', 'intro' => 'Choose by where it goes, how fast it must arrive, or how it is paid.',
                'sections' => [
                    $section('services', ['heading' => null, 'items' => [...$services, $item('Pickup at your address', 'Choose a day and a time window when you book.', 'house-door', 'page:book'), $item('Drop off at a branch', 'Bring your parcel in and leave with a receipt and a tracking number.', 'building', 'page:branches')]]),
                    $cta('What will it cost?', 'The calculator shows the full price for your parcel.', 'Calculate a price', 'page:rates'),
                ],
            ],
            'track' => ['description' => 'See where your parcel is now. Enter up to ten tracking numbers.', 'intro' => 'Enter one or more numbers from your receipt, label or message.', 'sections' => [$section('faqs', ['heading' => 'About tracking', 'topic' => 'Tracking'])]],
            'book' => ['description' => 'Book a courier online: enter both addresses, see the price and get a tracking number.', 'intro' => 'You see the price before you confirm.', 'sections' => []],
            'rates' => ['description' => 'Calculate the price of sending a parcel, with surcharges and tax included.', 'intro' => 'The price for every service we offer on your route.', 'sections' => [$section('faqs', ['heading' => 'About prices', 'topic' => 'Prices'])]],
            'domestic' => [
                'description' => 'Parcel and document delivery inside the country.', 'intro' => 'Delivery between the cities we serve.',
                'sections' => [
                    $text('<p>Send documents, small packages and larger parcels from one address to another. We collect from your door or accept the parcel at a branch.</p><h3>What the price depends on</h3><ul><li>the service you choose</li><li>the weight, or the volume if the parcel is large and light</li><li>extras such as insurance or cash on delivery</li></ul><h3>How to pack</h3><p>Use a strong box, fill empty space so nothing moves, and tape every opening. Put one label on the largest side.</p>'),
                    $section('coverage', ['heading' => 'Cities we serve']),
                    $cta('Ready to send?', 'Booking takes a few minutes.', 'Book a shipment', 'page:book'),
                ],
            ],
            'international' => [
                'description' => 'Sending parcels and documents abroad.', 'intro' => 'What to prepare before a parcel crosses a border.', 'starter' => true,
                'sections' => [
                    $text('<p>Tell us the destination, the contents and the value, and we tell you the price and the documents you need.</p><h3>Have this ready</h3><ul><li>a full address with postcode, and a phone number of the receiver</li><li>a clear description of each item, its quantity and value</li><li>an invoice, for goods that are sold</li></ul><p>Customs in the destination country may charge duty and tax. The receiver usually pays these before delivery.</p><p>Some goods cannot be sent, or only with a permit. See our list of prohibited items.</p>'),
                    $cta('Not sure about the rules?', 'Ask us before you send. It saves days at the border.', 'Contact us', 'page:contact'),
                ],
            ],
            'cod' => [
                'description' => 'We collect payment from your customer at delivery.', 'intro' => 'Your customer pays when the parcel arrives.', 'starter' => true,
                'sections' => [
                    $section('steps', ['heading' => 'How it works', 'items' => [$item('Enter the amount', 'Add the amount to collect when you book. It is printed on the label.'), $item('We collect it', 'The courier hands over the parcel against payment.'), $item('You receive it', 'Collected amounts are paid out to you as we agreed.')]]),
                    $text('<p>The fee for collecting is part of the price you see when booking. If the receiver refuses to pay, the parcel is not handed over and we ask you what to do next.</p>'),
                ],
            ],
            'ecommerce' => [
                'description' => 'Shipping for online shops: bulk booking, order import, labels and reports.', 'intro' => 'From order to doorstep, without typing addresses twice.',
                'sections' => [
                    $section('services', ['heading' => 'What a merchant account gives you', 'items' => [
                        $item('Order import', 'Upload a CSV or Excel file with your orders. Every row is checked before anything is booked.', 'file-earmark-text'), $item('Labels', 'Print shipping labels for a label printer or on A4 paper.', 'box-seam'),
                        $item('Address book', 'Save your warehouses and the customers you send to often.', 'geo-alt'), $item('Your team', 'Give colleagues their own sign-in and decide what each may do.', 'people'),
                        $item('Pickup requests', 'Ask for a collection from any of your locations.', 'clock'), $item('Reports', 'See what was delivered, what is late and what came back.', 'shield-check'),
                    ]]),
                    $cta('Start with your next order', 'Apply online. We check your details and open the account.', 'Open a merchant account', 'page:merchants'),
                ],
            ],
            'branches' => ['description' => 'Addresses, phone numbers and opening hours of our branches.', 'intro' => 'Drop off a parcel, collect one, or ask a question.', 'sections' => []],
            'contact' => ['description' => 'Phone, email and address of {company}, and a form to write to us.', 'intro' => 'Write to us, or call during opening hours.', 'sections' => []],
            'faq' => ['description' => 'Answers about booking, tracking, prices and delivery.', 'sections' => [$cta('Did not find it?', 'Send us your question.', 'Contact us', 'page:contact')]],
            'support' => [
                'description' => 'Help with a shipment: tracking, delivery problems, changes and complaints.', 'intro' => 'Have your tracking number ready. It is the quickest way for us to help.',
                'sections' => [
                    $section('services', ['heading' => null, 'items' => [
                        $item('Where is my parcel?', 'Tracking shows every step, day and night.', 'geo-alt', 'page:track'), $item('Change or cancel', 'Write to us as early as you can. After dispatch, changes take longer.', 'arrow-repeat', 'page:contact'),
                        $item('Damaged or missing', 'Keep the packaging, take photos and tell us the same day.', 'shield-check', 'page:contact'), $item('Speak to a branch', 'Phone numbers and opening hours of every branch.', 'headset', 'page:branches'),
                    ]]),
                    $section('faqs', ['heading' => 'Common questions']),
                    $section('contact', ['heading' => 'Reach us']),
                ],
            ],
            'terms' => [
                'description' => 'The conditions under which {company} carries shipments.', 'intro' => 'These conditions apply to every shipment we accept.', 'starter' => true,
                'sections' => [$text('<h2>1. Who we are</h2><p>{company}, {city}. You can reach us at {email} or {phone}.</p><h2>2. Booking</h2><p>A shipment is booked when you receive a tracking number. You confirm that the addresses, contents, weight and value you enter are correct. If the parcel weighs or measures more than booked, the price follows the real size.</p><h2>3. What we carry</h2><p>We do not carry the goods on our list of prohibited items. We may open a parcel when the law or safety requires it.</p><h2>4. Packing</h2><p>The sender packs the goods so that they withstand normal handling and transport.</p><h2>5. Price and payment</h2><p>The price shown when booking includes surcharges and tax. It is paid by the sender or, when chosen, by the receiver at delivery.</p><h2>6. Delivery</h2><p>Delivery times are estimates. We hand the parcel to the receiver or to an adult at the address. When delivery fails we try again, hold the parcel or return it.</p><h2>7. Cancellation</h2><p>A shipment can be cancelled until it is on its way.</p><h2>8. Complaints and liability</h2><p>Report damage or loss as soon as you notice it. Our liability follows the law that applies to us and the insurance you chose when booking.</p><h2>9. Changes</h2><p>The conditions in force on the day of booking apply to a shipment.</p>')],
            ],
            'privacy' => [
                'description' => 'What personal data {company} keeps, why, and your rights.', 'intro' => 'What we store about you, and what we do with it.', 'starter' => true,
                'sections' => [$text('<h2>What we store</h2><p>To carry a parcel we need the names, addresses and phone numbers of sender and receiver, and details of the parcel. If you have an account we also keep your email address, your saved addresses and when you last signed in. If you write to us, we keep your message.</p><h2>Why</h2><p>We use this to deliver, to calculate prices, to answer questions and to meet legal duties. We do not sell personal data.</p><h2>Who sees it</h2><p>Our staff and couriers see what they need for their work. Partners who deliver for us receive the details of that shipment. Public tracking shows the status and cities of a parcel, never names or addresses.</p><h2>Cookies</h2><p>This website uses one cookie to keep you signed in and to protect forms. It does not follow you to other websites.</p><h2>Your rights</h2><p>You can ask to see, correct or delete your data. Write to {email}.</p>')],
            ],
            'prohibited' => [
                'description' => 'Goods we cannot carry.', 'intro' => 'For everyone\'s safety, and because the law says so.', 'starter' => true,
                'sections' => [$text('<p>Do not send these goods. If you are unsure, ask before you book.</p><h3>Never</h3><ul><li>explosives, fireworks, ammunition and weapons</li><li>flammable liquids and gases, including aerosols and fuel</li><li>poisons, infectious substances and radioactive material</li><li>illegal drugs</li><li>counterfeit or stolen goods</li><li>live animals and human or animal remains</li></ul><h3>Only after asking us</h3><ul><li>lithium batteries and devices that contain them</li><li>medicines</li><li>food that spoils</li><li>cash, jewellery and other valuables</li><li>alcohol and tobacco</li></ul>')],
            ],
            'merchants' => ['description' => 'Apply for a merchant account with {company}: bulk booking, labels and reports.', 'intro' => 'For shops, manufacturers and offices that ship regularly.', 'sections' => []],
            'customer-login' => ['description' => 'Sign in to see your shipments.', 'intro' => 'See your shipments and saved addresses.', 'sections' => []],
            'merchant-login' => ['description' => 'Sign in to the merchant portal.', 'intro' => 'Book, print and follow your shipments.', 'sections' => []],
        ];
    }

    /** @return array<string, list<array{label: string, link: ?string, children: list<array{label: string, link: string}>}>> */
    public static function menus(): array
    {
        $item = fn (string $label, string $kind) => ['label' => $label, 'link' => "page:{$kind}"];
        $group = fn (string $label, ?string $kind, array $children) => ['label' => $label, 'link' => $kind ? "page:{$kind}" : null, 'children' => $children];

        return [
            'header' => [
                $group('Track', 'track', []),
                $group('Services', 'services', [$item('All services', 'services'), $item('Domestic shipping', 'domestic'), $item('International shipping', 'international'), $item('Cash on delivery', 'cod'), $item('E-commerce shipping', 'ecommerce')]),
                $group('Rates', 'rates', []), $group('Branches', 'branches', []), $group('Support', 'support', []),
            ],
            'footer' => [
                $group('Send', null, [$item('Book a shipment', 'book'), $item('Rate calculator', 'rates'), $item('Track a shipment', 'track'), $item('Prohibited items', 'prohibited')]),
                $group('Company', null, [$item('About us', 'about'), $item('Find a branch', 'branches'), $item('Contact us', 'contact')]),
                $group('Help', null, [$item('Customer support', 'support'), $item('Questions', 'faq'), $item('Open a merchant account', 'merchants')]),
            ],
            'legal' => [$group('Terms', 'terms', []), $group('Privacy', 'privacy', [])],
        ];
    }

    /** @return list<array{string, string, string}> topic, question, answer */
    public static function faqs(): array
    {
        return [
            ['Tracking', 'Where do I find my tracking number?', 'On the receipt, on the label, and on the page you see after booking online.'],
            ['Tracking', 'Why has my tracking not changed?', 'A new line appears when your parcel is received, sent on or handed over. Between two cities there can be some hours without one.'],
            ['Booking', 'Do I need an account to book?', 'No. An account saves your addresses and keeps your shipments together.'],
            ['Booking', 'Can I change a booking?', 'Contact us with your tracking number. Until the parcel is on its way most details can still be corrected.'],
            ['Prices', 'Why is my light parcel charged for more weight?', 'Large, light parcels take the space of heavier ones. We charge the higher of the real weight and the weight calculated from the size.'],
            ['Prices', 'Are there extra costs?', 'The price you see before booking includes surcharges and tax. It changes only if the parcel is heavier or larger than entered.'],
            ['Delivery', 'What happens if nobody is home?', 'We record the attempt and try again, or hold the parcel at a branch. Tracking shows which.'],
            ['Delivery', 'Can I collect the parcel myself?', 'Yes. Ask the branch that holds it, and bring identification.'],
        ];
    }
}
