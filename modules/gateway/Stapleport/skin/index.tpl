<form method="post" action="">
  <div id="{$GENERAL_TAB_ID|escape}" class="tab_content">
    <h3>Stapleport Collect</h3>
    <fieldset>
      <legend>Payment settings</legend>
      <div>
        <label for="sp-status">Status</label>
        <select id="sp-status" name="module[status]">
          <option value="0">Disabled</option>
          <option value="1" {$SELECT_status_1}>Enabled</option>
        </select>
      </div>
      <div>
        <label for="sp-mode">Network</label>
        <select id="sp-mode" name="module[mode]">
          <option value="test">Testnet · USDSP · no fulfillment</option>
          <option value="live" {$SELECT_mode_live}>Live · USDT on BNB Smart Chain</option>
        </select>
      </div>
      <p>Use a USD store and USD checkout. Set SP_TREASURY to your public recipient address and SP_DB to a private SQLite file outside the web root. Use separate files for test and live payments.</p>
      <p>Live payments are irreversible. Confirm the recipient and fees before enabling live mode. Schedule reconcile.php --scan every minute to keep checking orders after customers leave. See README for recovery and monitoring.</p>
    </fieldset>
  </div>
  <div class="form_control">
    <input type="hidden" name="token" value="{$SESSION_TOKEN}">
    <input type="submit" class="button" value="Save">
  </div>
</form>
