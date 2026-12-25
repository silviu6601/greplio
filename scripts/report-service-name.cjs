// Whether owner-entered text names a service, as opposed to an offer, a slogan, a contact detail or a statement.
// A word list cannot judge every phrase; the owner still reviews the draft before using it.
// Inlined into the prospect report and unit tested from tests/Unit.
function isServiceName(value) {
    var v = String(value).trim();
    var words = v.split(/\s+/);
    var rules = [
        /https?:|www\.|@|[$%#<>!?]|\.(com|net|org|nyc|io|co|us|biz|info|ai|app|shop)\b|\bdot (com|net|org|nyc|io|co|us|biz|info|ai|app|shop)\b/i, // links and prices
        /\(?\b\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}\b|\b\d{3}[.-]\d{4}\b|\b1-?8\d\d-?[a-z0-9-]{4,}|(\b(zero|one|two|three|four|five|six|seven|eight|nine)\b[\s-]*){5,}/i, // phone numbers
        /\b(buy|get)\b.*\b(one|two|\d+|free|off)\b|\bbogo\b|\b(\d+|two|three) for (\d+|one|two)\b|\bhalf (price|off)\b|\b(\d+|ten|twenty|thirty|fifty) (percent|dollars?|usd)\b|\d+ ?off\b(?!-)|\busd\b/i, // promotions
        /\b(clearance sale|(big|flash) sale|savings$|save (big|now|today)|(low|lowest) prices?|price match|best (price|offer)s?|(special|limited) offer|limited[- ]time|on sale|for free|cashback|hidden fees?|freebies?|gratis|from \$?\d+$)|^(sales?|deals?|discounts?|specials?|coupons?|promo(tion)?s?)$/i,
        /\b(senior|military|student|veteran|teacher)s?'? discounts?\b|\bdiscounts? for (seniors|students|veterans|military|teachers)\b/i, // more promotions
        /\b(holiday|spring|summer|autumn|fall|winter|weekly|daily|monthly|weekend|black friday|cyber monday|christmas|new year)('s)? (sales?|specials?|deals?|offers?|discounts?)\b|\bsale (on now|this (week|month))\b|\bsale$/i,
        /\bcoupons? inside\b|\bmention this ad\b|\bno extra (charge|cost)\b|^(lorem ipsum|idk)\b/i,
        /(^|[^\w-])(?<!(gluten|sugar|dairy|lead|smoke|nut|tax|pain|mess|odor|toll|hands|allergen|interest|cruelty)[ -])free(?![\w-])/i,
        /(^|[^\w-])(best|cheapest|guaranteed?|unbeatable|top[- ]rated|number (one|1)|#1|world[- ]class|award[- ]winning|five[- ]star|5[- ]star|trusted|no\.? ?1)(?![\w-])/i, // claims
        /^(licensed|insured|affordable|cheap|amazing|great)\b.*\b(insured|prices?|service|work)$|^no job\b|^just do it$/i, // slogans
        /\b(we|our|you|your|yourself|my)\b|\bus$|\b(call|text|visit|email|contact) (us|me|now|today)\b|\b(call|text|email)\b.*\b(today|now|at)\b|\b(act|book|order|shop) (now|today|online)\b|\bsatisfaction\b/i,
        /^open\b.*\b(now|24|hours|late|today|daily)\b|\bwelcome$|^refer\b|\bsince (19|20)\d\d\b|\b(family|locally)[- ]owned\b|^(quality|premier|professional|reliable|fast)\b.*\b(work|service|provider)$/i, // slogans
        /\b\d+ [a-z0-9 ]*\b(street|avenue|road|boulevard)\b/i, // addresses
        /^(test|none|yes|no|n\/a|na|asdf\w*|abc|xxx+)$/i,
        /(?<!\b(mr|mrs|ms|dr|st|mt|u|u\.s))\.\s|\.$/i, // sentences
    ];
    return v.length > 2 && words.length <= 8 && /[a-z]{2}/i.test(v) && !rules.some(function (rule) { return rule.test(v); });
}
if (typeof module !== 'undefined') { module.exports = isServiceName; }
