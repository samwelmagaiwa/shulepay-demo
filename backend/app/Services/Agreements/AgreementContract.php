<?php

namespace App\Services\Agreements;

use App\Services\PlatformProfile;

/**
 * The wording of the ShulePay service agreement, its terms and its privacy policy, in
 * Swahili and English. build() fills in the parties and the chosen package and returns the
 * structured document the school sees, signs and (as a snapshot) the platform keeps.
 *
 * NOTE: this is a working draft of standard SaaS terms, not legal advice. Have it reviewed by
 * a Tanzanian advocate before relying on it, and bump config('agreements.version') whenever the
 * wording changes.
 */
final class AgreementContract
{
    /**
     * @param  array{school: array, plan: string, months: int, students: int, rate_cents: int, amount_cents: int, currency: string, date: string, reference: ?string, signatory: ?array}  $c
     */
    public static function build(array $c, string $locale): array
    {
        $locale = $locale === 'en' ? 'en' : 'sw';
        $provider = PlatformProfile::provider();
        $money = fn (int $cents) => number_format($cents / 100, 0, '.', ',');

        $v = [
            '{provider}' => $provider['name'],
            '{product}' => $provider['product'],
            '{client}' => $c['school']['name'],
            '{plan}' => strtoupper($c['plan']),
            '{months}' => (string) $c['months'],
            '{students}' => (string) $c['students'],
            '{currency}' => $c['currency'],
            '{rate}' => $money($c['rate_cents']),
            '{total}' => $money($c['amount_cents']),
            '{due}' => (string) PlatformProfile::paymentDueDays(),
        ];

        $text = $locale === 'en' ? self::english() : self::swahili();
        $fill = fn (string $s) => strtr($s, $v);

        $parts = [];
        foreach ($text['parts'] as $key => $part) {
            $clauses = [];
            foreach ($part['clauses'] as $i => [$title, $body]) {
                $clauses[] = ['no' => $part['letter'].($i + 1), 'title' => $fill($title), 'text' => $fill($body)];
            }
            $parts[] = ['key' => $key, 'letter' => $part['letter'], 'title' => $fill($part['title']), 'clauses' => $clauses];
        }

        return [
            'version' => config('agreements.version'),
            'locale' => $locale,
            'title' => $text['title'],
            'subtitle' => $fill($text['subtitle']),
            'reference' => $c['reference'],
            'date' => $c['date'],
            'parties' => [
                'provider' => array_filter([
                    'name' => $provider['name'], 'product' => $provider['product'], 'address' => $provider['address'],
                    'phone' => $provider['phone'], 'email' => $provider['email'], 'tin' => $provider['tin'],
                ]),
                'client' => array_filter([
                    'name' => $c['school']['name'], 'registration_number' => $c['school']['registration_number'] ?? null,
                    'address' => trim(implode(', ', array_filter([$c['school']['district'] ?? null, $c['school']['region'] ?? null]))),
                    'phone' => $c['school']['phone'] ?? null, 'email' => $c['school']['email'] ?? null,
                ]),
            ],
            'summary' => [
                ['label' => $text['labels']['package'], 'value' => $v['{plan}']],
                ['label' => $text['labels']['students'], 'value' => $v['{students}']],
                ['label' => $text['labels']['rate'], 'value' => "{$v['{currency}']} {$v['{rate}']}"],
                ['label' => $text['labels']['period'], 'value' => $locale === 'en' ? "{$v['{months}']} month(s)" : "miezi {$v['{months}']}"],
                ['label' => $text['labels']['total'], 'value' => "{$v['{currency}']} {$v['{total}']}", 'emphasis' => true],
            ],
            'signatory' => $c['signatory'] ?? null,
            'parts' => $parts,
        ];
    }

    private static function swahili(): array
    {
        return [
            'title' => 'Makubaliano ya Huduma',
            'subtitle' => 'Matumizi ya mfumo wa {product} kati ya {provider} na {client}',
            'labels' => ['package' => 'Kifurushi', 'students' => 'Wanafunzi waliosajiliwa', 'rate' => 'Ada kwa mwanafunzi / mwezi', 'period' => 'Kipindi', 'total' => 'Jumla ya kulipa'],
            'parts' => [
                'agreement' => [
                    'letter' => 'A', 'title' => 'Sehemu ya A — Makubaliano ya Huduma',
                    'clauses' => [
                        ['Pande za makubaliano', 'Makubaliano haya yanafanywa kati ya {provider} ("Mtoa Huduma"), mmiliki na mwendeshaji wa mfumo wa {product}, na {client} ("Mteja"), shule inayotumia mfumo huo, kupitia mwakilishi wake aliyeidhinishwa aliyetia saini hapa chini.'],
                        ['Huduma', '{product} ni mfumo wa kielektroniki wa kusimamia fedha na shughuli za shule: ada, ankara, malipo, wanafunzi, mahudhurio, mitihani na ripoti. Mtoa Huduma anampa Mteja haki isiyo ya kipekee na isiyohamishika ya kutumia mfumo kupitia kifurushi cha {plan} kwa kipindi cha makubaliano haya.'],
                        ['Kifurushi na ada', 'Kifurushi: {plan}. Wanafunzi waliosajiliwa wakati wa makubaliano: {students}. Ada: {currency} {rate} kwa mwanafunzi kwa mwezi. Kipindi: miezi {months}. Jumla ya ada: {currency} {total}. Ada inakokotolewa kwa idadi ya wanafunzi waliosajiliwa wakati wa makubaliano, na inaweza kurekebishwa wakati wa kuhuisha kulingana na idadi mpya ya wanafunzi na bei zilizopo wakati huo.'],
                        ['Malipo baada ya matumizi (post-paid)', 'Mteja ametumia kipindi cha majaribio bila malipo. Huduma ya kulipia inaanza pale (a) Mtoa Huduma anapokubali makubaliano haya, na (b) Mteja anapolipa jumla ya ada kwa njia atakazoelekezwa na malipo hayo kuthibitishwa. Malipo yanatakiwa ndani ya siku {due} tangu Mtoa Huduma kukubali makubaliano. Mtoa Huduma atatoa risiti kwa kila malipo. Hakuna makato ya moja kwa moja kutoka kwa Mteja.'],
                        ['Muda na kuhuisha', 'Kipindi cha huduma kinaanza tarehe ya kuwezeshwa na kinaisha baada ya miezi {months}. Kuhuisha ni kwa malipo mapya, na Mteja atakumbushwa kabla ya kuisha. Kipindi kikiisha kuna muda mfupi wa neema; ukiisha bila malipo, akaunti inasimamishwa hadi malipo yafanyike. Data ya Mteja inabaki salama wakati wa kusimamishwa.'],
                        ['Wajibu wa Mteja', 'Mteja atatoa taarifa sahihi, atalinda nenosiri na akaunti za watumiaji wake, atawaruhusu watumiaji walioidhinishwa pekee, atatumia mfumo kwa madhumuni halali, na atahakikisha wazazi, walezi na wafanyakazi wamefahamishwa jinsi data zao zinavyotumika.'],
                        ['Wajibu wa Mtoa Huduma', 'Mtoa Huduma atatoa huduma kwa uangalifu wa kitaalamu, atahifadhi nakala za akiba za data, ataimarisha usalama wa mfumo, na atatoa msaada wa kiufundi katika saa za kazi.'],
                    ],
                ],
                'terms' => [
                    'letter' => 'B', 'title' => 'Sehemu ya B — Masharti na Vigezo',
                    'clauses' => [
                        ['Matumizi yanayokubalika', 'Mteja hatatumia mfumo kuvunja sheria, kuingilia au kuhujumu mfumo, kushiriki akaunti kwa watu wasioidhinishwa, wala kutuma ujumbe wa kero, wa udanganyifu au wa matangazo yasiyoruhusiwa kupitia SMS.'],
                        ['SMS na huduma za watu wengine', 'Ujumbe wa SMS hupita kwa watoa huduma wa SMS. Mteja anawajibika kwa maudhui ya ujumbe anaoutuma, na Sender ID lazima iwe imesajiliwa kwa mtoa huduma husika. Huduma ya SMS kwa kila shule huwashwa na Mtoa Huduma.'],
                        ['Upatikanaji wa huduma', 'Mtoa Huduma atajitahidi kwa busara kuweka mfumo ukipatikana. Matengenezo yaliyopangwa yatatangazwa mapema inapowezekana. Hakuna uhakika wa mfumo kupatikana bila kukatika.'],
                        ['Kusimamisha na kusitisha', 'Mtoa Huduma anaweza kusimamisha huduma kwa kutolipa au kukiuka masharti haya, baada ya taarifa. Mteja anaweza kusitisha kwa taarifa ya maandishi ya siku 30. Ada iliyolipwa kwa kipindi kilichoanza hairejeshwi isipokuwa kwa kosa la Mtoa Huduma. Baada ya kusitisha, Mteja atapewa siku 30 kuhamisha data yake.'],
                        ['Mali bunifu', 'Mfumo, msimbo wake na muundo wake ni mali ya Mtoa Huduma. Data inayoingizwa na Mteja ni mali ya Mteja.'],
                        ['Ukomo wa dhima', 'Kwa kiwango kinachoruhusiwa na sheria, Mtoa Huduma hatawajibika kwa hasara zisizo za moja kwa moja. Dhima yake ya jumla haitazidi ada alizolipa Mteja kwa kipindi cha sasa cha huduma.'],
                        ['Sheria na utatuzi wa migogoro', 'Makubaliano haya yanatawaliwa na sheria za Jamhuri ya Muungano wa Tanzania. Migogoro itatatuliwa kwanza kwa mazungumzo; ikishindikana, kwa mahakama zenye mamlaka nchini Tanzania.'],
                        ['Saini ya kielektroniki', 'Pande zinakubali kwamba kuingiza nenosiri la akaunti na kuthibitisha, kisha kuwasilisha makubaliano haya, ni saini ya kielektroniki ya Mteja yenye nguvu ya kisheria kwa mujibu wa sheria za miamala ya kielektroniki za Tanzania. Muda wa kusaini, anwani ya IP na kifaa vinahifadhiwa kama ushahidi. Makubaliano yanakuwa na nguvu pale Mtoa Huduma anapoyakubali.'],
                    ],
                ],
                'privacy' => [
                    'letter' => 'C', 'title' => 'Sehemu ya C — Sera ya Faragha na Ulinzi wa Data',
                    'clauses' => [
                        ['Data tunayochakata', 'Data ya shule (wanafunzi, walezi, wafanyakazi, ada, malipo, mahudhurio na mitihani) na data ya watumiaji wa mfumo (jina, barua pepe na simu).'],
                        ['Majukumu', 'Mteja ndiye mdhibiti wa data na Mtoa Huduma ndiye mchakataji. Mtoa Huduma anachakata data kwa maelekezo ya Mteja tu na kwa kuzingatia Sheria ya Ulinzi wa Taarifa Binafsi ya Tanzania.'],
                        ['Matumizi ya data', 'Data inatumika kutoa huduma pekee. Hatuuzi data ya Mteja wala kuitumia kwa matangazo. Tunashiriki namba za simu na ujumbe na watoa huduma wa SMS kwa kiasi kinachohitajika kutuma ujumbe tu.'],
                        ['Usalama', 'Kila shule ina hifadhidata yake iliyotengwa na shule nyingine. Nenosiri zinahifadhiwa kwa njia ya kificho cha upande mmoja, mawasiliano yamesimbwa (HTTPS), na ufikiaji unadhibitiwa kwa majukumu ya watumiaji. Nakala za akiba huchukuliwa mara kwa mara.'],
                        ['Uhifadhi na kufuta', 'Data inahifadhiwa kwa muda wa huduma. Baada ya kusitisha, Mteja ana siku 30 za kuhamisha data; baadaye inafutwa isipokuwa sheria inahitaji ihifadhiwe.'],
                        ['Haki za wahusika', 'Wanafunzi, wazazi na wafanyakazi wanaweza kuomba kuona, kusahihisha au kufuta data zao kupitia shule. Mtoa Huduma atamsaidia Mteja kutimiza maombi hayo, na atamjulisha Mteja bila kuchelewa endapo ukiukaji wa usalama wa data utatokea.'],
                    ],
                ],
            ],
        ];
    }

    private static function english(): array
    {
        return [
            'title' => 'Service Agreement',
            'subtitle' => 'Use of the {product} platform between {provider} and {client}',
            'labels' => ['package' => 'Package', 'students' => 'Enrolled students', 'rate' => 'Fee per student / month', 'period' => 'Period', 'total' => 'Total payable'],
            'parts' => [
                'agreement' => [
                    'letter' => 'A', 'title' => 'Part A — Service Agreement',
                    'clauses' => [
                        ['Parties', 'This agreement is made between {provider} (the "Provider"), owner and operator of the {product} platform, and {client} (the "Client"), a school using the platform, through its authorised representative who signs below.'],
                        ['The Service', '{product} is an electronic system for managing school finances and operations: fees, invoices, payments, students, attendance, exams and reports. The Provider grants the Client a non-exclusive, non-transferable right to use the platform under the {plan} package for the term of this agreement.'],
                        ['Package and fees', 'Package: {plan}. Students enrolled at signing: {students}. Fee: {currency} {rate} per student per month. Period: {months} month(s). Total fee: {currency} {total}. The fee is calculated on the number of students enrolled when the agreement is made, and may be adjusted at renewal to reflect the then-current enrolment and prices.'],
                        ['Payment after use (post-paid)', 'The Client has used the free trial period. The paid service begins once (a) the Provider accepts this agreement and (b) the Client pays the total fee by the methods it is directed to, and the payment is confirmed. Payment is due within {due} days of the Provider accepting the agreement. The Provider will issue a receipt for every payment. Nothing is deducted automatically from the Client.'],
                        ['Term and renewal', 'The service period starts on the date of activation and ends after {months} month(s). Renewal is by a new payment, and the Client will be reminded before the period ends. After the period there is a short grace period; if it passes without payment the account is suspended until payment is made. The Client\'s data remains safe during suspension.'],
                        ['Client responsibilities', 'The Client will give accurate information, protect the passwords and accounts of its users, allow only authorised users, use the platform lawfully, and make sure parents, guardians and staff are informed how their data is used.'],
                        ['Provider responsibilities', 'The Provider will deliver the service with professional care, keep backup copies of data, maintain the security of the platform, and provide technical support during working hours.'],
                    ],
                ],
                'terms' => [
                    'letter' => 'B', 'title' => 'Part B — Terms and Conditions',
                    'clauses' => [
                        ['Acceptable use', 'The Client will not use the platform to break the law, interfere with or disrupt the platform, share accounts with unauthorised persons, or send abusive, fraudulent or unsolicited promotional messages by SMS.'],
                        ['SMS and third-party services', 'SMS messages pass through SMS providers. The Client is responsible for the content of messages it sends, and a Sender ID must be registered with the relevant provider. SMS for each school is switched on by the Provider.'],
                        ['Availability', 'The Provider will use reasonable efforts to keep the platform available. Planned maintenance will be announced in advance where possible. Uninterrupted availability is not guaranteed.'],
                        ['Suspension and termination', 'The Provider may suspend the service for non-payment or breach of these terms, after notice. The Client may terminate by 30 days\' written notice. Fees paid for a period already started are not refunded except for the Provider\'s fault. After termination the Client has 30 days to export its data.'],
                        ['Intellectual property', 'The platform, its code and its design belong to the Provider. Data entered by the Client belongs to the Client.'],
                        ['Limitation of liability', 'To the extent the law allows, the Provider is not liable for indirect losses. Its total liability will not exceed the fees paid by the Client for the current service period.'],
                        ['Governing law and disputes', 'This agreement is governed by the laws of the United Republic of Tanzania. Disputes will first be settled by negotiation, and failing that by the competent courts of Tanzania.'],
                        ['Electronic signature', 'The parties agree that entering the account password to confirm, and then submitting this agreement, is the Client\'s electronic signature with legal effect under Tanzanian electronic transactions law. The time of signing, IP address and device are recorded as evidence. The agreement takes effect when the Provider accepts it.'],
                    ],
                ],
                'privacy' => [
                    'letter' => 'C', 'title' => 'Part C — Privacy and Data Protection Policy',
                    'clauses' => [
                        ['Data we process', 'School data (students, guardians, staff, fees, payments, attendance and exams) and platform user data (name, email and phone).'],
                        ['Roles', 'The Client is the data controller and the Provider is the processor. The Provider processes data only on the Client\'s instructions and in line with the Tanzanian Personal Data Protection Act.'],
                        ['Use of data', 'Data is used only to provide the service. We do not sell the Client\'s data or use it for advertising. We share phone numbers and message text with SMS providers only as far as needed to send messages.'],
                        ['Security', 'Each school has its own database, separate from other schools. Passwords are stored as one-way hashes, communication is encrypted (HTTPS), and access is controlled by user roles. Backup copies are taken regularly.'],
                        ['Retention and deletion', 'Data is kept for the length of the service. After termination the Client has 30 days to export it; afterwards it is deleted unless the law requires it to be kept.'],
                        ['Rights of data subjects', 'Students, parents and staff may ask through the school to see, correct or delete their data. The Provider will help the Client meet such requests, and will tell the Client without delay if a data security breach occurs.'],
                    ],
                ],
            ],
        ];
    }
}
