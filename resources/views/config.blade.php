<div class="mb-3">
    <label for="spTreasury">Public receiving wallet (never a private key)</label>
    <input class="form-control" id="spTreasury" name="treasury" required pattern="0x[a-fA-F0-9]{40}" value="{{ old('treasury', $gateway->data['treasury'] ?? '') }}">
    @error('treasury') <div class="text-danger">{{ $message }}</div> @enderror
</div>
<div class="mb-3">
    <label for="spMode">Settlement</label>
    <select class="form-select" name="mode" id="spMode">
        <option value="test">Stapleport Testnet (78756) · free USDSP · no delivery</option>
        <option value="live" @selected(old('mode', $gateway->data['mode'] ?? '') === 'live')>BNB Smart Chain (56) · real USDT · deliver on confirmation</option>
    </select>
    <small>Signed-in buyers only. One-time USD/EUR orders. Uses Stapleport and public exchange rates. Read the service disclosures before enabling.</small>
</div>
