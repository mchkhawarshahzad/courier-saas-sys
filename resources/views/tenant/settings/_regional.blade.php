<x-field name="currency" label="Currency" :options="$currencies" :value="$tenant->currency" hint="The default for prices and reports." />
<x-field name="timezone" label="Time zone" :options="array_combine($timezones, $timezones)" :value="$tenant->timezone" hint="All dates and times in the system use it." />
<x-field name="locale" label="Language" :options="$locales" :value="$tenant->locale" hint="More languages will be added in later releases." />
