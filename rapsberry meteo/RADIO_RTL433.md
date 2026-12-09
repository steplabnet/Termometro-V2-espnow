# 433 MHz reception with an RTL-SDR dongle (stazionemeteo.local)

Switched 2026-12-08. The Tinkerforge Outdoor Weather Bricklet (UID `EEL`) was disconnected and stopped receiving. A Nooelec NESDR SMArt v5 (RTL2832U + R820T, serial 19774499) on USB replaces it, decoded by `rtl_433`.

## How it fits together

```
dongle -> rtl_433 -> rtl433-collector.py -> /run/rtl433/devices.json -> meteo.py (RtlOutdoorWeather)
                                                                        -> radioscan.php (web page)
```

- **`rtl433-collector.service`** is the only program that opens the dongle. It runs `rtl_433` as user `rtl433` and keeps every device heard (first and last seen, packet count, latest readings, signal) in `/run/rtl433/devices.json`, which is in RAM because it is rewritten up to once a second. A copy goes to `/var/lib/rtl433/devices.json` on the SD card every 30 min and when the service stops; after a reboot the collector starts from that copy.
- **`meteo.py`** reads that file through the class `RtlOutdoorWeather`. It answers with the same tuples as `BrickletOutdoorWeather` (1/10 °C, 1/10 m/s, 1/10 mm, wind direction 0..15, seconds since last reading), so `read_weather()` and the boot scan are unchanged. `RADIO_SOURCE = "tinkerforge"` brings the bricklet back.
- **`radioscan.php`** (http://stazionemeteo.local/radioscan.php) lists every device on 433 MHz, live, with the Pi's Ethernet and Wi-Fi addresses in the header.

## Sensors

The ids are the ones the sensors transmit, so they match the old Tinkerforge ids and `sensor_roles.json` did not change.

| Role | Payload field | rtl_433 model | id |
|---|---|---|---|
| main (sun) | `temp`, `humi`, `wind`, `gust`, `rain`, `wdir` | Fineoffset-WHx080 | 127 |
| ombra (shade) | `tombra`, `hombra` | Fineoffset-WH2A | 191 |
| mobile | `tMobile`, `hMobile` | Fineoffset-WH2A | 20 |

`RtlOutdoorWeather` only takes Fine Offset devices with a plausible temperature (-40..70 °C). Anything else on the band (neighbours, misdecodes such as a "Sharp-SPC775" at 102 °C) is ignored. A device with wind or rain fields is a station; one with only temperature and humidity is a sensor.

A role whose id the receiver has **never** heard takes a free active sensor. A known id that is only silent for a while keeps its role, so a neighbour's sensor cannot take it over.

**Fixing a role by hand:** http://stazionemeteo.local/sensori.php lists the Fine Offset devices heard and lets Sole (`main`), Ombra (`ombra`) and Interno (`mobile`) be set to an id. The choice is saved in `/var/www/html/sensor_roles_manual.json` (written only by the page). `meteo.py` applies it within a few seconds and keeps that id until it is changed on the page: no boot scan and no automatic switch, even after a reboot or while the sensor is silent. "Automatico" removes the role from the file. After a battery change a sensor transmits with a new id, so set it again there.

## Install (needs sudo, not done by deploy_pi.sh)

```sh
sudo apt-get install rtl-433 rtl-sdr
printf 'blacklist dvb_usb_rtl28xxu\nblacklist rtl2832\nblacklist rtl2832_sdr\nblacklist rtl2830\n' | sudo tee /etc/modprobe.d/blacklist-rtlsdr.conf
sudo useradd --system --no-create-home --shell /usr/sbin/nologin -G plugdev rtl433
sudo install -m 755 rtl433-collector.py /usr/local/bin/
sudo install -m 644 rtl433-collector.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now rtl433-collector
```

`meteo.py` and `radioscan.php` go through `deploy_pi.sh` as usual.

The DVB-T kernel driver grabs the dongle as a TV tuner unless blacklisted. Until the next reboot librtlsdr detaches it by itself.

## Collector settings

Set through a drop-in (`sudo systemctl edit rtl433-collector`):

| Variable | Default | |
|---|---|---|
| `RTL433_FREQ` | `433.92M` | One or more frequencies, space separated. |
| `RTL433_HOP` | `30` | Seconds per frequency when there are several. |
| `RTL433_RATE` | rtl_433 default | Sample rate, e.g. `250k` or `1024k`. |

### Gain is fixed at 40 dB

`/etc/systemd/system/rtl433-collector.service.d/gain.conf` sets `RTL433_GAIN=40`. Tested 2026-12-09, about 4 min per setting, same antenna position (on the dongle, next to the Pi):

| Gain | Station 127 SNR | Shade 191 SNR | Noise floor |
|---|---|---|---|
| auto | 4.6-4.7 dB | 4.3-4.5 dB | -4.6 dB (saturated, RSSI ~0 dB) |
| 40 | 7.5-8.6 dB | 6.7-9.1 dB | -15.6 dB |
| 30 | nothing decoded | nothing decoded | |

With auto gain the tuner sat near its maximum and dozens of one-off Secplus-v1 / Generic-Remote "devices" were noise decodes. The margin is narrow (40 works, 30 does not): moving the dongle away from the Pi on a USB extension is the next step, then repeat the test.

### Hopping to 868 MHz works, but costs 433 packets: not enabled

rtl_433 raises the sample rate to 1 MHz by itself as soon as one frequency is above 800 MHz.

**2026-12-08, rtl_433 22.11, auto gain**, alternating 433.92 / 868.3 MHz every 30 s: 868 worked, but **no 433 MHz packet at all** arrived, at 1 MHz and with 250k forced. The only device found on 868.3 MHz was a neighbour's Fine Offset WH24/WH65B station (id 125), decoded twice by two decoders.

**2026-12-09, rtl_433 25.12, gain 40**, 6 min per phase, packets decoded:

| Device | 433.92 only (250k) | 433.92 only, 1024k | hop 433.92 / 868.3, 30 s (1 MHz) |
|---|---|---|---|
| 20 (WH2A, Interno, SNR ~15 dB) | 13 | 11 | 9 |
| 127 (WHx080, station, SNR ~10 dB) | 11 | 7 | 4 |
| 129 (WH2A, SNR ~7.6 dB) | 3 | 0 | 0 |
| anything on 868 MHz | | | none |

433 now keeps working while hopping, but the station arrives about half as often, its SNR drops from ~10.6 to ~7 dB, and the weakest sensor is lost already at the higher sample rate, before any hopping. With no own device on 868 MHz there is nothing to gain, so the collector stays on 433.92 MHz alone. A second dongle is still the way to listen to 868.

## Going back to Tinkerforge

- Last Tinkerforge-only `meteo.py`: commit `f4de18e`. Commit `d074886` already has the rtl_433 version.
- On the Pi: `/home/admin/Desktop/meteo/backup-tinkerforge-20261208/` (`meteo.py`, `meteo.service`, `sensor_roles.json`, `LEGGIMI.txt`).
- Or set `RADIO_SOURCE = "tinkerforge"` and redeploy `meteo.py`.

## New SD card (2026-12-08)

The Pi now runs on a new 64 GB card: Raspberry Pi OS 13 (Trixie) **64 bit**, Lite (no desktop), Python 3.13, PHP 8.4. It has rtl_433 **25.12** built from source in `/usr/local` (source in `/usr/local/src/rtl_433`). What was carried over from the old card:

- `/var/www/html` (without `*.bak*` and the stale `meteo.py`), `Desktop/meteo`, `timbratura_bot` (with `config.json`, `tasks.json`, `settings.json`), `logs`, `/var/lib/{bot_access,meteo-health,rtl433}`.
- The systemd units (no `brickd`), sudoers `010_pi-nopasswd` + `mqtt-bridge`, systemd watchdog 15 s, journal (persistent at first, in RAM since the same evening: see below), `config.txt` (i2c, audio off, watchdog, disable-bt, no serial console), `i2c-dev`, the 4 Wi-Fi profiles with their priorities and power save off.
- mosquitto: local broker + `passwd` + persistence. **No bridge.**
- Tailscale state, so it is the same node (100.65.64.89). It advertises `192.168.1.0/24`, so IPv4 and IPv6 forwarding are on (`/etc/sysctl.d/99-tailscale.conf`).
- Adafruit Blinka (`board`, `busio`) installed with `pip --user --break-system-packages` for `admin`, as before.

Not carried over: Tinkerforge (`brickd`, Python bindings), the desktop, CUPS, VNC, the `watchdog` daemon (it never worked: systemd holds `/dev/watchdog`).

### Sparing the new card

Set up the same evening; measured with `/proc/diskstats` over 2 min, from 67 writes / 556 KB down to 36 writes / 228 KB.

- `devices.json` in RAM (`/run/rtl433`), copied to `/var/lib/rtl433` every 30 min and at stop.
- journald `Storage=volatile`, `RuntimeMaxUse=32M` (`/etc/systemd/journald.conf.d/50-volatile.conf`).
- Apache access log off: `CustomLog` commented out in `000-default.conf`, `a2disconf other-vhosts-access-log`. The error log is still on the card.
- mosquitto `log_dest syslog` (so into the RAM journal: `journalctl -u mosquitto`).
- tailscaled `FLAGS="--no-logs-no-support"` in `/etc/default/tailscaled`: no log buffer in `/var/lib/tailscale`, and no logs for Tailscale support.

Each changed file has a `.bak-20261208` copy next to it. Still written: `systemd/timesync/clock`, `meteo-health/.rw-test` (on purpose, every 2 min), `timbratura_bot/schedule_state.json`, and the rare writes of `crono.db`, `alarms.db` and the battery JSON files.

Rescue copy of the old card (home, `/etc`, Tailscale state, `/usr/local`): `backup_pi_20261208/oldsd-rescue.tar.gz`.

## SD card warning (old card)

On 2026-12-08, `dpkg -V` found about 20 system files whose content no longer matches their package. Among them are `/usr/bin/arm-linux-gnueabihf-ar`, `libpython3.11.so.1.0` and `apt-mark`. These are files that never change, so the 8 GB card (made 04/2022) is failing. Building rtl_433 25.12 from source stopped because `ar` is corrupt; nothing was installed. Plan: a new card with Raspberry Pi OS 13 (64 bit), then move the services over. A full backup of the Pi's data was taken the same day (`backup_pi_20261208`, kept out of git).

When moving to the new card:
- **mosquitto:** carry over `conf.d/default.conf` (listener 1883, no anonymous) and `passwd` (user `stzionemeteo`). **Leave out `conf.d/bridge.conf`.** It bridged `guardian/#` to the Tailscale host "smartconnect" (100.95.138.116) for an earlier test that is no longer needed. That host had been offline for 20 days, and the bridge only retried every ~90 s and filled the log.
- `/var/www/html/meteo.py` (August) is a stale copy that does not run. Do not carry it over: `meteo.py` runs from `/home/admin/Desktop/meteo`.
