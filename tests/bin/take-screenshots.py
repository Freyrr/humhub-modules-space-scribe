"""Marketplace screenshots of the module pages, from the development HumHub
of tests/docker-compose.yml filled by tests/bin/dev-setup.sh.

Usage, from the module root (Chrome, selenium and PyMuPDF needed):
    python tests/bin/take-screenshots.py [folder for the exported files]

English screenshots go to resources/screenshots (listed in module.json, shown
on the Marketplace); the same screenshots in Italian go to
resources/screenshots/it. The exports are real downloads made with the page.
"""
import base64
import os
import re
import subprocess
import sys
import tempfile
import time
from pathlib import Path

import fitz
from PIL import Image
from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.webdriver.common.by import By

BASE = 'http://localhost:' + os.environ.get('SCRIBE_DEV_PORT', '8091')
REPO = Path(__file__).resolve().parents[2]
SETUP = (REPO / 'tests' / 'bin' / 'dev-setup.sh').read_text(encoding='utf-8')
USER = re.search(r"^ADMIN_USER=(\S+)", SETUP, re.M).group(1)
PW = re.search(r"^ADMIN_PASS='([^']+)'", SETUP, re.M).group(1)
COMPOSE = ['docker', 'compose', '-f', 'tests/docker-compose.yml', 'exec', '-T', 'db',
           'mariadb', '-u', 'humhub', '-phumhub', 'humhub', '-e']
CHROME = r'C:\Program Files\Google\Chrome\Application\chrome.exe'
SPACE = BASE + '/s/website-redesign'
LANGS = {'en': ('en-US', 'Export conversation'), 'it': ('it-IT', 'Esporta conversazione')}


def set_user_language(code):
    subprocess.run(COMPOSE + ["UPDATE user SET language='%s' WHERE id=1" % code],
                   cwd=REPO, check=True, capture_output=True)


def set_description(space, text):
    subprocess.run(COMPOSE[:-1] + ['--default-character-set=utf8mb4', '-e',
                   "UPDATE space SET description='%s' WHERE name='%s'" % (text, space)],
                   cwd=REPO, check=True, capture_output=True)


def get_description(space):
    out = subprocess.run(COMPOSE[:-1] + ['--default-character-set=utf8mb4', '-N', '--raw', '-e',
                         "SELECT description FROM space WHERE name='%s'" % space],
                         cwd=REPO, check=True, capture_output=True)
    return out.stdout.decode('utf-8').strip()


def shoot(driver, out, height=900):
    driver.execute_cdp_cmd('Emulation.setDeviceMetricsOverride', {
        'width': 1280, 'height': height, 'deviceScaleFactor': 1, 'mobile': False,
    })
    time.sleep(0.5)
    png = driver.execute_cdp_cmd('Page.captureScreenshot', {'format': 'png', 'captureBeyondViewport': True})
    out.write_bytes(base64.b64decode(png['data']))
    print(out)


def export(driver, value, folder):
    driver.get(SPACE + '/space-scribe/space')
    time.sleep(1.5)
    driver.find_element(By.CSS_SELECTOR, f'#space-scribe-export input[value={value}]').click()
    submit = driver.find_element(By.CSS_SELECTOR, '#space-scribe-export button[type=submit]')
    driver.execute_script('arguments[0].scrollIntoView({block: "center", behavior: "instant"})', submit)
    submit.click()
    for _ in range(60):
        time.sleep(0.5)
        files = list(folder.glob('*.' + value))
        if files:
            return files[0]
    raise RuntimeError('No download of ' + value)


def delete_exports(driver):
    """Those of the language before, on the page that is open."""
    while driver.find_elements(By.CSS_SELECTOR, '#space-scribe-exports form button'):
        driver.find_element(By.CSS_SELECTOR, '#space-scribe-exports form button').click()
        time.sleep(1.5)
        driver.find_element(By.CSS_SELECTOR, '.modal.show [data-modal-confirm]').click()
        time.sleep(2.5)


def choose(driver, names):
    for name in names:
        driver.find_element(By.XPATH, f"//ol[@id='space-scribe-list']//label[contains(., '{name}')]/input").click()


def run(lang, out_dir, exports):
    chrome_language, entry = LANGS[lang]
    out_dir.mkdir(parents=True, exist_ok=True)
    exports.mkdir(parents=True, exist_ok=True)
    set_user_language(lang)
    o = Options()
    o.binary_location = CHROME
    o.add_argument('--headless=new')
    o.add_argument('--lang=' + chrome_language)
    o.add_argument('--window-size=1280,1400')
    o.add_argument('--hide-scrollbars')
    o.add_experimental_option('prefs', {
        'intl.accept_languages': chrome_language,
        'download.default_directory': str(exports),
        'plugins.always_open_pdf_externally': True,
        # Or Chrome keeps XML files unconfirmed, waiting for a click.
        'safebrowsing.enabled': True,
    })
    d = webdriver.Chrome(options=o)
    try:
        d.get(BASE + '/user/auth/login')
        time.sleep(1.5)
        d.find_element(By.ID, 'login_username').send_keys(USER)
        d.find_element(By.ID, 'continue-button').click()
        time.sleep(1.5)
        d.find_element(By.ID, 'login_password').send_keys(PW)
        d.find_element(By.ID, 'login-button').click()
        time.sleep(2.5)

        # From the stream to the page, with the menu behind the gear icon.
        d.get(SPACE)
        time.sleep(2)
        entries = d.find_elements(By.CSS_SELECTOR, '#space-header-controls-menu .dropdown-menu a')
        d.find_element(By.CSS_SELECTOR, '#space-header-controls-menu .dropdown-toggle').click()
        time.sleep(0.5)
        labels = [e.text.strip() for e in entries]
        print(lang, 'menu:', labels)
        shoot(d, out_dir / 'menu.png')
        # Without the rest of the stream.
        Image.open(out_dir / 'menu.png').crop((0, 0, 1280, 720)).save(out_dir / 'menu.png', optimize=True)
        entries[labels.index(entry)].click()
        time.sleep(2)
        delete_exports(d)
        shoot(d, out_dir / 'export.png')
        d.get(BASE + '/space-scribe/admin')
        time.sleep(2)
        shoot(d, out_dir / 'settings.png')

        # Several spaces: a real export by the queue, then the page with
        # the result and a new choice.
        d.get(BASE + '/space-scribe/bulk')
        time.sleep(2)
        delete_exports(d)
        choose(d, ['Website redesign', 'Announcements', 'Events'])
        d.find_element(By.CSS_SELECTOR, '#space-scribe-bulk input[value=pdf]').click()
        submit = d.find_element(By.CSS_SELECTOR, '#space-scribe-bulk button[type=submit]')
        d.execute_script('arguments[0].scrollIntoView({block: "center", behavior: "instant"})', submit)
        time.sleep(0.5)
        submit.click()
        time.sleep(2)
        print(lang, d.find_element(By.ID, 'space-scribe-exports').text.replace('\n', ' | '))
        for _ in range(90):
            # The page follows the export by itself.
            ready = d.find_elements(By.CSS_SELECTOR, '.space-scribe-export-done a')
            if ready:
                break
            time.sleep(1)
        ready[0].click()
        choose(d, ['Website redesign', 'Events', 'Announcements'])
        d.find_element(By.CSS_SELECTOR, '#space-scribe-list li:nth-child(3) [data-move=up]').click()
        print(lang, [e.text for e in d.find_elements(By.CSS_SELECTOR, '#space-scribe-list li')])
        shoot(d, out_dir / 'spaces.png')
        for button in d.find_elements(By.CSS_SELECTOR, '#space-scribe-exports form button')[:1]:
            button.click()
            time.sleep(1)

        # The notice before a PDF export with text in Arabic.
        before = get_description('Events')
        set_description('Events', 'مرحبا بكم')
        try:
            d.get(BASE + '/space-scribe/bulk')
            time.sleep(2)
            choose(d, ['Website redesign', 'Events'])
            d.find_element(By.CSS_SELECTOR, '#space-scribe-bulk input[value=pdf]').click()
            d.execute_script("document.querySelector('#space-scribe-bulk button[type=submit]').click()")
            for _ in range(40):
                time.sleep(0.5)
                if d.find_elements(By.CSS_SELECTOR, '.modal.show .space-scribe-notice-spaces li'):
                    break
            else:
                raise RuntimeError('No notice')
            time.sleep(1)
            # As high as the page: the shade covers only the window.
            shoot(d, out_dir / 'notice.png', 1070)
        finally:
            set_description('Events', before.replace("'", "''"))

        for value in ('pdf', 'docx', 'md', 'txt', 'json', 'xml'):
            print(export(d, value, exports))
    finally:
        d.quit()

    # The pages of the PDF, side by side.
    pdf = fitz.open(next(exports.glob('*.pdf')))
    pages = []
    for page in list(pdf)[:2]:
        pixels = page.get_pixmap(dpi=96)
        pages.append(Image.frombytes('RGB', (pixels.width, pixels.height), pixels.samples))
    gap = 24
    sheet = Image.new('RGB', (sum(p.width + gap for p in pages) + gap, pages[0].height + 2 * gap), (225, 229, 235))
    x = gap
    for page in pages:
        sheet.paste(page, (x, gap))
        x += page.width + gap
    sheet.save(out_dir / 'pdf.png', optimize=True)
    print(out_dir / 'pdf.png')


if __name__ == '__main__':
    target = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(tempfile.mkdtemp())
    try:
        run('en', REPO / 'resources' / 'screenshots', target / 'en')
        run('it', REPO / 'resources' / 'screenshots' / 'it', target / 'it')
    finally:
        set_user_language('')
