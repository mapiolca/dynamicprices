"""Exercise dynamic price workflows with real Dolibarr sessions in CI."""

import csv
import io
import json
import os
import re
import subprocess
import sys
from http.cookiejar import CookieJar
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, Request, build_opener, urlopen


ROOT = "http://127.0.0.1:8123"
PAGE = "/custom/dynamicsprices/cost_mass_update.php"
TOKEN = re.compile(r'name="token"\s+value="([^"]+)"')


def fetch(opener, path, **fields):
    data = urlencode(fields).encode() if fields else None
    try:
        with opener.open(ROOT + path, data=data, timeout=10) as response:
            return response.status, response.read().decode(errors="replace")
    except HTTPError as error:
        return error.code, error.read().decode(errors="replace")


def read_token(body):
    matches = TOKEN.findall(body)
    assert matches, "Dolibarr rendered no form token"
    return matches[-1]


def login(account):
    opener = build_opener(HTTPCookieProcessor(CookieJar()))
    _, page = fetch(opener, "/index.php?lang=en_US")
    fetch(
        opener, "/index.php",
        actionlogin="login", username=account, password="DynamicPrices-CI-fixture-2026!",
        token=read_token(page),
    )
    return opener


def check_costs(phase):
    subprocess.run(["php", "test/module_activation_upgrade_test.php", phase], check=True)


def main():
    admin = login("dynamicprices-admin-ci")
    status, denied = fetch(admin, PAGE + "?lang=en_US")
    assert denied.strip() != "Include of main fails", "The installed page could not load Dolibarr"
    assert 'id="actionlogin"' not in denied, "The fixture admin did not authenticate"
    assert 'value="confirm"' not in denied, "The administrator without the functional right could open the form"
    assert status == 403 or "Access denied" in denied, f"Expected a native denial, received HTTP {status}"

    editor = login("dynamicprices-mass-ci")
    status, page = fetch(editor, PAGE)
    assert status == 200 and 'name="search_product"' in page, "The authorized mass page did not load"
    status, preview = fetch(editor, PAGE, action="preview", token=read_token(page), search_product="DP-")
    assert status == 200 and "DP-CRON-CI" in preview and "DP-A-KIT-CI" in preview
    assert "DP-FOREIGN-CI" not in preview, "The preview exposed the product from the other entity"
    status, csv_preview = fetch(
        editor, PAGE, action="export_csv", token=read_token(preview), search_product="DP-",
    )
    assert status == 200, "The preview export did not load"
    rows = list(csv.DictReader(io.StringIO(csv_preview)))
    assert [row["product_ref"] for row in rows] == ["DP-0-KIT-CI", "DP-A-KIT-CI", "DP-CRON-CI"], (
        "The preview should keep the reference order, with both kits displayed first"
    )
    check_costs("mass-before")

    _, missing = fetch(editor, PAGE, action="confirm", search_product="DP-")
    assert "Token" in missing or "token" in missing, "The missing token was not reported"
    check_costs("mass-before")

    _, page = fetch(editor, PAGE)
    status, confirmed = fetch(editor, PAGE, action="confirm", token=read_token(page), search_product="DP-")
    assert status == 200 and "DP-CRON-CI" in confirmed, "The authorized confirmation did not complete"
    check_costs("mass-after")
    assert [float(row["new_dynamic_cost_price"]) for row in rows] == [180.0, 60.0, 30.0], (
        "The preview must apply the recalculated component cost to the kit"
    )
    print("Dolibarr HTTP: authorized mass update preserves display order and recalculates the component before its kit.")


def replay_supplier_tariff():
    for new_price in (50, 45):
        data = {
            "qty": 1, "buyprice": new_price, "price_base_type": "HT",
            "fourn_id": 93100, "availability": 0, "ref_fourn": "DP-JOURNAL-CI", "tva_tx": 0,
        }
        request = Request(
            ROOT + "/api/index.php/products/93100/purchase_prices",
            data=json.dumps(data).encode(),
            headers={
                "DOLAPIKEY": os.environ["DYNAMICPRICES_RECIPE_API_KEY"],
                "Content-Type": "application/json",
                "Accept": "application/json",
            },
        )
        try:
            with urlopen(request, timeout=10) as response:
                assert response.status == 200 and json.load(response) == 93201, (
                    "The native API must return the original supplier price line"
                )
        except HTTPError as error:
            response = json.loads(error.read())
            raise RuntimeError(f"Native purchase API returned {error.code}: {response['error']['message']}") from None


def approve_sale(proposal_id):
    page = "/custom/dynamicsprices/supplierjournal/proposals.php"
    details = f"{page}?id={proposal_id}&lang=en_US"
    editor = login("dynamicprices-mass-ci")
    status, body = fetch(editor, details)
    assert status == 200 and re.search(r'<td>-29(?:[.,]0+)? → 15(?:[.,]0+)?</td>', body), (
        "Expected the published and proposed margins at the same cost"
    )
    assert re.search(r'<td>-48[.,]\d+ % → 25(?:[.,]0+)? %</td>', body), "Expected both margins on cost"
    assert re.search(r'<td>-93[.,]\d+ % → 20(?:[.,]0+)? %</td>', body), "Expected both margins on selling price"
    form = re.search(
        r'<form[^>]*>\s*<input[^>]*name="token"[^>]*>\s*<input[^>]*name="action" value="decide".*?</form>',
        body,
        re.DOTALL,
    )
    assert form and 'value="approve"' in form[0], "The authorized proposal did not render the decision form"
    fetch(editor, page, action="decide", id=proposal_id, decision="approve")
    _, pending = fetch(editor, details)
    assert 'value="approve"' in pending, "An approval without CSRF token changed the proposal"

    status, decided = fetch(
        editor, page, action="decide", id=proposal_id, decision="approve", token=read_token(pending),
    )
    assert status == 200 and 'value="approve"' not in decided, "The native approval did not close the decision form"
    print("Dolibarr HTTP: displayed both margins, refused a missing CSRF token and approved the replacement.")


if __name__ == "__main__":
    if sys.argv[1:] == ["supplier"]:
        replay_supplier_tariff()
    elif len(sys.argv) == 3 and sys.argv[1] == "approval":
        approve_sale(int(sys.argv[2]))
    else:
        main()
