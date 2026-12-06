<script setup>
import { watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';

// Lightsail regions with a representative city. Pick one to fill the form; everything stays editable.
const presets = [
    { region: 'eu-west-2', zone: 'eu-west-2a', cc: 'GB', country: 'United Kingdom', city: 'London', code: 'lon', lat: 51.5074, lng: -0.1278 },
    { region: 'eu-central-1', zone: 'eu-central-1a', cc: 'DE', country: 'Germany', city: 'Frankfurt', code: 'fra', lat: 50.1109, lng: 8.6821 },
    { region: 'eu-west-1', zone: 'eu-west-1a', cc: 'IE', country: 'Ireland', city: 'Dublin', code: 'dub', lat: 53.3498, lng: -6.2603 },
    { region: 'eu-west-3', zone: 'eu-west-3a', cc: 'FR', country: 'France', city: 'Paris', code: 'par', lat: 48.8566, lng: 2.3522 },
    { region: 'eu-north-1', zone: 'eu-north-1a', cc: 'SE', country: 'Sweden', city: 'Stockholm', code: 'sto', lat: 59.3293, lng: 18.0686 },
    { region: 'us-east-1', zone: 'us-east-1a', cc: 'US', country: 'United States', city: 'Ashburn', code: 'ash', lat: 39.0438, lng: -77.4874 },
    { region: 'us-east-2', zone: 'us-east-2a', cc: 'US', country: 'United States', city: 'Columbus', code: 'cmh', lat: 39.9612, lng: -82.9988 },
    { region: 'us-west-2', zone: 'us-west-2a', cc: 'US', country: 'United States', city: 'Portland', code: 'pdx', lat: 45.5152, lng: -122.6784 },
    { region: 'ca-central-1', zone: 'ca-central-1a', cc: 'CA', country: 'Canada', city: 'Montreal', code: 'mtl', lat: 45.5019, lng: -73.5674 },
    { region: 'ap-south-1', zone: 'ap-south-1a', cc: 'IN', country: 'India', city: 'Mumbai', code: 'bom', lat: 19.076, lng: 72.8777 },
    { region: 'ap-southeast-1', zone: 'ap-southeast-1a', cc: 'SG', country: 'Singapore', city: 'Singapore', code: 'sin', lat: 1.3521, lng: 103.8198 },
    { region: 'ap-southeast-2', zone: 'ap-southeast-2a', cc: 'AU', country: 'Australia', city: 'Sydney', code: 'syd', lat: -33.8688, lng: 151.2093 },
    { region: 'ap-northeast-1', zone: 'ap-northeast-1a', cc: 'JP', country: 'Japan', city: 'Tokyo', code: 'tyo', lat: 35.6762, lng: 139.6503 },
    { region: 'ap-northeast-2', zone: 'ap-northeast-2a', cc: 'KR', country: 'South Korea', city: 'Seoul', code: 'sel', lat: 37.5665, lng: 126.978 },
];
const bundles = [
    { id: 'nano_3_0', label: 'Nano — 0.5 GB RAM, 1 TB transfer' },
    { id: 'micro_3_0', label: 'Micro — 1 GB RAM, 2 TB transfer' },
    { id: 'small_3_0', label: 'Small — 2 GB RAM, 3 TB transfer (default)' },
    { id: 'medium_3_0', label: 'Medium — 4 GB RAM, 4 TB transfer' },
    { id: 'large_3_0', label: 'Large — 8 GB RAM, 5 TB transfer' },
];

const form = useForm({
    preset: '', hostname: '', country_code: '', country_name: '', city: '', lat: '', lng: '',
    provider_region: '', provider_zone: '', bundle_id: 'small_3_0', capacity_peers: 500, ipv4: '',
});
watch(() => form.preset, (i) => {
    const p = presets[i];
    if (!p) return;
    Object.assign(form, {
        hostname: `${p.cc.toLowerCase()}-${p.code}-01`, country_code: p.cc, country_name: p.country, city: p.city,
        lat: p.lat, lng: p.lng, provider_region: p.region, provider_zone: p.zone,
    });
});
const submit = () => form.transform(({ preset, ...d }) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v])))
    .post('/admin/servers');
</script>

<template>
    <Head title="Add server" />
    <PageHeader title="Add server" subtitle="Registers the node and issues a one-time enrollment token. The machine itself is created by Terraform and Ansible.">
        <template #breadcrumb><Link href="/admin/servers" class="text-sm text-slate-500 hover:underline">← Servers</Link></template>
    </PageHeader>

    <form class="card max-w-3xl space-y-6 p-6" @submit.prevent="submit">
        <div>
            <label class="label" for="preset">Location preset</label>
            <select id="preset" v-model="form.preset" class="input">
                <option value="">Choose a Lightsail region…</option>
                <option v-for="(p, i) in presets" :key="p.region" :value="i">{{ p.city }}, {{ p.country }} ({{ p.region }})</option>
            </select>
        </div>

        <fieldset class="grid gap-4 sm:grid-cols-2">
            <legend class="mb-2 text-sm font-semibold text-slate-900">Identity and location</legend>
            <div>
                <label class="label" for="hostname">Hostname</label>
                <input id="hostname" v-model="form.hostname" class="input font-mono" placeholder="gb-lon-01" required>
                <p class="mt-1 text-xs text-slate-500">country-city-number; becomes &lt;hostname&gt;.vpn.ashlabtech.ng</p>
                <p v-if="form.errors.hostname" class="field-error">{{ form.errors.hostname }}</p>
            </div>
            <div>
                <label class="label" for="city">City</label>
                <input id="city" v-model="form.city" class="input" required>
                <p v-if="form.errors.city" class="field-error">{{ form.errors.city }}</p>
            </div>
            <div>
                <label class="label" for="cc">Country code</label>
                <input id="cc" v-model="form.country_code" class="input uppercase" maxlength="2" required>
                <p v-if="form.errors.country_code" class="field-error">{{ form.errors.country_code }}</p>
            </div>
            <div>
                <label class="label" for="cn">Country name</label>
                <input id="cn" v-model="form.country_name" class="input" required>
                <p v-if="form.errors.country_name" class="field-error">{{ form.errors.country_name }}</p>
            </div>
            <div>
                <label class="label" for="lat">Latitude</label>
                <input id="lat" v-model="form.lat" class="input" inputmode="decimal">
                <p v-if="form.errors.lat" class="field-error">{{ form.errors.lat }}</p>
            </div>
            <div>
                <label class="label" for="lng">Longitude</label>
                <input id="lng" v-model="form.lng" class="input" inputmode="decimal">
                <p v-if="form.errors.lng" class="field-error">{{ form.errors.lng }}</p>
            </div>
        </fieldset>

        <fieldset class="grid gap-4 sm:grid-cols-2">
            <legend class="mb-2 text-sm font-semibold text-slate-900">Infrastructure</legend>
            <div>
                <label class="label" for="region">AWS region</label>
                <input id="region" v-model="form.provider_region" class="input font-mono" placeholder="eu-west-2">
                <p v-if="form.errors.provider_region" class="field-error">{{ form.errors.provider_region }}</p>
            </div>
            <div>
                <label class="label" for="zone">Availability zone</label>
                <input id="zone" v-model="form.provider_zone" class="input font-mono" placeholder="eu-west-2a">
                <p v-if="form.errors.provider_zone" class="field-error">{{ form.errors.provider_zone }}</p>
            </div>
            <div>
                <label class="label" for="bundle">Lightsail bundle</label>
                <select id="bundle" v-model="form.bundle_id" class="input">
                    <option v-for="b in bundles" :key="b.id" :value="b.id">{{ b.label }}</option>
                </select>
            </div>
            <div>
                <label class="label" for="cap">Peer capacity</label>
                <input id="cap" v-model.number="form.capacity_peers" type="number" min="1" max="60000" class="input">
                <p class="mt-1 text-xs text-slate-500">Used for load balancing. 500 suits a Small bundle.</p>
                <p v-if="form.errors.capacity_peers" class="field-error">{{ form.errors.capacity_peers }}</p>
            </div>
            <div>
                <label class="label" for="ip">Public IPv4 (optional)</label>
                <input id="ip" v-model="form.ipv4" class="input font-mono" placeholder="filled in after provisioning">
                <p v-if="form.errors.ipv4" class="field-error">{{ form.errors.ipv4 }}</p>
            </div>
        </fieldset>

        <div class="flex justify-end gap-2 border-t border-slate-100 pt-4">
            <Link href="/admin/servers" class="btn-secondary">Cancel</Link>
            <button class="btn-primary" :disabled="form.processing">Register server</button>
        </div>
    </form>
</template>
